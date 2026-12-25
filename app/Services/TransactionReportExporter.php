<?php

namespace App\Services;

use App\Models\Expense;
use App\Models\Member;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\Transaction;
use App\Support\Qty;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Color;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class TransactionReportExporter
{
    public function data(int $tenantId, ?int $storeId, Carbon $from, Carbon $to, float|array $factor, ?Request $page = null): array
    {
        $factorForStore = fn (int|string|null $id): float => is_array($factor)
            ? (float) ($factor[(int) $id] ?? 1)
            : $factor;
        $salesQuery = Transaction::where('tenant_id', $tenantId)
            ->where('status', 'completed')
            ->where('transaction_type', 'sale')
            ->when($storeId, fn ($query) => $query->where('store_id', $storeId))
            ->whereBetween('transacted_at', [$from, $to]);
        $details = (clone $salesQuery)->with(['items', 'user', 'member', 'payments', 'store'])
            ->orderBy('transacted_at')->orderBy('id');
        $expensesQuery = Expense::where('tenant_id', $tenantId)
            ->when($storeId, fn ($query) => $query->where('store_id', $storeId))
            ->whereBetween('expense_date', [$from->toDateString(), $to->toDateString()]);

        if ($page) {
            $search = trim($page->string('q')->toString());
            if ($search !== '') {
                $like = '%'.$search.'%';
                $details->where(fn ($query) => $query->where('invoice_no', 'like', $like)
                    ->orWhereHas('user', fn ($user) => $user->where('name', 'like', $like))
                    ->orWhereHas('member', fn ($member) => $member->where('name', 'like', $like))
                    ->orWhereHas('items', fn ($items) => $items->where('product_name', 'like', $like))
                    ->orWhere('payment_method', 'like', $like)
                    ->orWhereHas('payments', fn ($payments) => $payments->where('method', 'like', $like)->orWhere('provider', 'like', $like)));
            }
            $transactions = $details->paginate(50)->withQueryString()->fragment('report-details');
            $expenseRows = $expensesQuery->selectRaw('store_id, SUM(amount) as amount')->groupBy('store_id')->get();
            $rows = $salesQuery->with(['items:id,transaction_id,product_name,cost,quantity,subtotal',
                'payments:id,transaction_id,method,provider,amount', 'store:id,name'])->lazyById(200);
        } else {
            $transactions = $details->get();
            $expenseRows = $expensesQuery->with('user')->orderBy('expense_date')->get();
            $rows = $transactions;
        }

        $scaledExpenses = $expenseRows->sum(fn (Expense $expense) => (float) $expense->amount * $factorForStore($expense->store_id));
        $scaledSales = $scaledCost = $scaledTax = $scaledService = 0.0;
        $depositUsed = $depositFallback = 0.0;
        $days = $methods = $products = $stores = [];
        foreach ($rows as $transaction) {
            $id = $transaction->store_id;
            $scale = $factorForStore($id);
            $total = (float) $transaction->total * $scale;
            $scaledSales += $total;
            $scaledTax += $transaction->tax_amount * $scale;
            $scaledService += $transaction->service_charge * $scale;
            $date = $transaction->transacted_at->toDateString();
            $days[$date] = ($days[$date] ?? 0) + $total;
            $stores[$id] ??= (object) ['store' => $transaction->store?->name ?? 'Warung', 'sales' => 0, 'transactions' => 0];
            $stores[$id]->sales += $total;
            $stores[$id]->transactions++;

            foreach ($transaction->items as $item) {
                $scaledCost += $item->cost * $item->quantity * $scale;
                $name = $item->product_name;
                $products[$name] ??= (object) ['name' => $name, 'quantity' => 0, 'sales' => 0];
                $products[$name]->quantity += $item->quantity;
                $products[$name]->sales += $item->subtotal * $scale;
            }

            if ($transaction->payment_method === 'deposit') {
                $depositFallback += $total;
            }
            $change = (float) $transaction->change_amount;
            $seen = [];
            $receipts = $transaction->payments->isEmpty()
                ? [(object) ['method' => $transaction->payment_method, 'provider' => null, 'amount' => $transaction->total]]
                : $transaction->payments;
            foreach ($receipts as $payment) {
                $amount = (float) $payment->amount;
                if ($payment->method === 'cash' && $change > 0 && $transaction->payments->isNotEmpty()) {
                    $deduction = min($amount, $change);
                    $amount -= $deduction;
                    $change -= $deduction;
                }
                $amount *= $scale;
                if ($amount <= 0 && $transaction->payments->isNotEmpty()) {
                    continue;
                }
                if ($payment->method === 'deposit') {
                    $depositUsed += $amount;
                }
                $key = $payment->method.'|'.($payment->provider ?: '-');
                $methods[$key] ??= (object) ['payment_method' => $payment->method, 'provider' => $payment->provider, 'total' => 0, 'count' => 0];
                $methods[$key]->total += $amount;
                if (!isset($seen[$key])) {
                    $methods[$key]->count++;
                    $seen[$key] = true;
                }
            }
        }

        ksort($days);
        $daily = collect($days)->map(fn ($total, $date) => (object) ['date' => $date, 'total' => round($total, 2)])->values();
        $payments = collect($methods)->values();
        foreach ($payments as $payment) {
            $payment->total = round($payment->total, 2);
        }
        $productSales = collect($products)->sortByDesc('quantity')->values();
        $storeComparison = collect($stores)->sortByDesc('sales')->values();
        foreach ($productSales->concat($storeComparison) as $row) {
            $row->sales = round($row->sales, 2);
        }
        $newMembers = Member::where('tenant_id', $tenantId)->whereBetween('created_at', [$from, $to])->count();
        $topupRows = DB::table('deposit_transactions')->where('tenant_id', $tenantId)->where('type', 'credit')
            ->whereNull('transaction_id')
            ->where(fn ($query) => $query->whereIn('payment_method', ['cash', 'transfer'])->orWhereNull('payment_method'))
            ->when($storeId, fn ($query) => $query->where('store_id', $storeId))->whereBetween('created_at', [$from, $to])
            ->selectRaw('store_id, payment_method, COUNT(*) as receipts, SUM(amount) as amount')
            ->groupBy('store_id', 'payment_method')->get();
        $topups = $topupRows->groupBy(fn ($row) => $row->payment_method ?: 'cash')->map(fn (Collection $rows, string $method) => (object) [
            'method' => $method,
            'count' => (int) $rows->sum('receipts'),
            'total' => round($rows->sum(fn ($row) => (float) $row->amount * $factorForStore($row->store_id)), 2),
        ])->values();
        $depositUsed = round($depositUsed, 2) ?: round($depositFallback, 2);

        return [
            'transactions' => $transactions,
            'expenseRows' => $expenseRows,
            'sales' => round($scaledSales, 2),
            'cost' => round($scaledCost, 2),
            'expenses' => round($scaledExpenses, 2),
            'tax' => round($scaledTax, 2),
            'service' => round($scaledService, 2),
            'profit' => round($scaledSales - $scaledTax - $scaledCost - $scaledExpenses, 2),
            'daily' => $daily,
            'payments' => $payments,
            'products' => $productSales,
            'newMembers' => $newMembers,
            'topups' => $topups,
            'depositUsed' => $depositUsed,
            'turnoverNetDeposit' => round($scaledSales - $depositUsed, 2),
            'storeComparison' => $storeComparison,
        ];
    }

    public function workbook(array $data, Tenant $tenant, Store $store, Carbon $from, Carbon $to, string $type, float|array $factor): Spreadsheet
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getProperties()
            ->setCreator($tenant->name)
            ->setTitle('Laporan transaksi '.$store->name)
            ->setSubject('Laporan '.($type === 'non_real' ? 'non-riil' : 'riil'))
            ->setDescription('Laporan transaksi dan pengeluaran POS Warung');

        $summary = $spreadsheet->getActiveSheet();
        $summary->setTitle('Ringkasan');
        $transactionsSheet = $spreadsheet->createSheet()->setTitle('Transaksi');
        $expensesSheet = $spreadsheet->createSheet()->setTitle('Pengeluaran');

        $this->buildTransactionsSheet($transactionsSheet, $data['transactions'], $tenant, $store, $from, $to, $type, $factor);
        $this->buildExpensesSheet($expensesSheet, $data['expenseRows'], $tenant, $store, $from, $to, $type, $factor);
        $this->buildSummarySheet($summary, $tenant, $store, $from, $to, $type, $factor, count($data['transactions']), count($data['expenseRows']));

        $spreadsheet->setActiveSheetIndex(0);

        return $spreadsheet;
    }

    private function buildSummarySheet(Worksheet $sheet, Tenant $tenant, Store $store, Carbon $from, Carbon $to, string $type, float|array $factor, int $transactionCount, int $expenseCount): void
    {
        $sheet->setShowGridlines(false);
        $sheet->mergeCells('A1:D1')->setCellValue('A1', 'LAPORAN TRANSAKSI');
        $sheet->mergeCells('A2:D2')->setCellValue('A2', $tenant->name.' · '.$store->name);
        $sheet->mergeCells('A3:D3')->setCellValue('A3', $from->translatedFormat('d M Y').' – '.$to->translatedFormat('d M Y').' · '.($type === 'non_real' ? $this->factorLabel($factor) : 'Riil'));

        $lastTransaction = max(5, 4 + $transactionCount);
        $sheet->fromArray([
            ['Indikator', 'Nilai', 'Keterangan'],
            ['Omzet', "=SUM('Transaksi'!K5:K{$lastTransaction})", 'Total dibayar pelanggan, termasuk service & pajak'],
            ['HPP', "=SUM('Transaksi'!L5:L{$lastTransaction})", 'Modal menu terjual'],
            ['Pengeluaran', "=SUM('Pengeluaran'!E5:E".max(5, 4 + $expenseCount).')', 'Biaya operasional'],
            ['Laba Kotor', '=B6-B12-B7', 'Omzet tanpa pajak dikurangi HPP'],
            ['Laba Bersih', '=B6-B12-B7-B8', 'Setelah pajak, HPP, dan pengeluaran'],
            ['Service charge', "=SUM('Transaksi'!N5:N{$lastTransaction})", 'Sudah termasuk dalam omzet'],
            ['Pajak', "=SUM('Transaksi'!O5:O{$lastTransaction})", 'Termasuk dalam omzet, untuk disetor'],
        ], null, 'A5');

        $sheet->getStyle('A1:D1')->applyFromArray([
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '465D8B']],
            'font' => ['bold' => true, 'size' => 18, 'color' => ['rgb' => 'FFFFFF']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_LEFT, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(34);
        $sheet->getStyle('A2:A3')->getFont()->setColor(new Color('74819A'));
        $this->styleHeader($sheet, 'A5:C5');
        $sheet->getStyle('A6:B12')->getBorders()->getBottom()->setBorderStyle(Border::BORDER_HAIR)->getColor()->setRGB('E2E7F0');
        $sheet->getStyle('B6:B12')->getNumberFormat()->setFormatCode('"Rp" #,##0');
        $sheet->getStyle('A10:C10')->applyFromArray([
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'E8EDF7']],
            'font' => ['bold' => true, 'color' => ['rgb' => '465D8B']],
        ]);
        $sheet->getColumnDimension('A')->setWidth(23);
        $sheet->getColumnDimension('B')->setWidth(20);
        $sheet->getColumnDimension('C')->setWidth(46);
        $sheet->getColumnDimension('D')->setWidth(4);
        $sheet->freezePane('A5');
        $sheet->getTabColor()->setRGB('465D8B');
    }

    private function buildTransactionsSheet(Worksheet $sheet, Collection $transactions, Tenant $tenant, Store $store, Carbon $from, Carbon $to, string $type, float|array $factor): void
    {
        $sheet->setShowGridlines(false);
        $sheet->mergeCells('A1:P1')->setCellValue('A1', 'RINCIAN TRANSAKSI · '.strtoupper($type === 'non_real' ? $this->factorLabel($factor) : 'RIIL'));
        $sheet->mergeCells('A2:P2')->setCellValue('A2', $tenant->name.' · '.$store->name.' · '.$from->format('d/m/Y').'–'.$to->format('d/m/Y'));
        $headers = ['Invoice', 'Waktu', 'Layanan', 'Meja / Platform', 'Kasir', 'Member', 'Item', 'Pembayaran', 'Subtotal', 'Diskon', 'Omzet', 'HPP', 'Laba Kotor', 'Service', 'Pajak', 'Cabang'];
        $sheet->fromArray($headers, null, 'A4');

        $row = 5;
        foreach ($transactions as $transaction) {
            $rowFactor = $this->factorForStore($factor, $transaction->store_id);
            $cost = $transaction->items->sum(fn ($item) => $item->cost * $item->quantity) * $rowFactor;
            $items = $transaction->items->map(fn ($item) => $item->product_name.' × '.Qty::format($item->quantity))->implode(', ');
            $payment = $transaction->payments->isNotEmpty()
                ? $transaction->payments->map(fn ($pay) => strtoupper($pay->method).($pay->provider ? ' '.$pay->provider : '').' '.number_format((float) $pay->amount * $rowFactor, 0, ',', '.'))->implode(' + ')
                : strtoupper((string) $transaction->payment_method);
            $service = match ($transaction->service_type) {
                'takeaway' => 'Take Away',
                'online' => 'Ojek Online',
                default => 'Dine In',
            };
            $serviceDetail = match ($transaction->service_type) {
                'dine_in' => 'Meja '.($transaction->table_number ?: '-'),
                'online' => $transaction->online_platform ?: '-',
                default => 'Dibawa pulang',
            };
            $sheet->fromArray([[
                $transaction->invoice_no,
                ExcelDate::PHPToExcel($transaction->transacted_at),
                $service,
                $serviceDetail,
                $transaction->user->name,
                $transaction->member?->name ?? 'Umum',
                $items,
                $payment,
                (float) $transaction->subtotal * $rowFactor,
                (float) $transaction->discount * $rowFactor,
                (float) $transaction->total * $rowFactor,
                (float) $cost,
                "=K{$row}-O{$row}-L{$row}",
                (float) $transaction->service_charge * $rowFactor,
                (float) $transaction->tax_amount * $rowFactor,
                $transaction->store?->name,
            ]], null, "A{$row}");
            $row++;
        }

        $lastRow = max(5, $row - 1);
        $this->styleTitleRows($sheet, 'A1:P1');
        $this->styleHeader($sheet, 'A4:P4');
        $sheet->freezePane('A5');
        $sheet->setAutoFilter("A4:P{$lastRow}");
        $sheet->getStyle("B5:B{$lastRow}")->getNumberFormat()->setFormatCode('dd mmm yyyy hh:mm');
        $sheet->getStyle("I5:O{$lastRow}")->getNumberFormat()->setFormatCode('"Rp" #,##0');
        $sheet->getStyle("G5:H{$lastRow}")->getAlignment()->setWrapText(true);
        foreach (['A' => 23, 'B' => 20, 'C' => 15, 'D' => 18, 'E' => 19, 'F' => 18, 'G' => 42, 'H' => 26, 'I' => 16, 'J' => 14, 'K' => 16, 'L' => 16, 'M' => 17, 'N' => 14, 'O' => 14, 'P' => 20] as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }
        $sheet->getTabColor()->setRGB('637BA8');
    }

    private function buildExpensesSheet(Worksheet $sheet, Collection $expenses, Tenant $tenant, Store $store, Carbon $from, Carbon $to, string $type, float|array $factor): void
    {
        $sheet->setShowGridlines(false);
        $sheet->mergeCells('A1:E1')->setCellValue('A1', 'RINCIAN PENGELUARAN · '.strtoupper($type === 'non_real' ? $this->factorLabel($factor) : 'RIIL'));
        $sheet->mergeCells('A2:E2')->setCellValue('A2', $tenant->name.' · '.$store->name.' · '.$from->format('d/m/Y').'–'.$to->format('d/m/Y'));
        $sheet->fromArray(['Tanggal', 'Kategori', 'Keterangan', 'Dicatat Oleh', 'Nominal'], null, 'A4');

        $row = 5;
        foreach ($expenses as $expense) {
            $rowFactor = $this->factorForStore($factor, $expense->store_id);
            $sheet->fromArray([[
                ExcelDate::PHPToExcel($expense->expense_date),
                $expense->category,
                $expense->description,
                $expense->user->name,
                (float) $expense->amount * $rowFactor,
            ]], null, "A{$row}");
            $row++;
        }

        $lastRow = max(5, $row - 1);
        $this->styleTitleRows($sheet, 'A1:E1');
        $this->styleHeader($sheet, 'A4:E4');
        $sheet->freezePane('A5');
        $sheet->setAutoFilter("A4:E{$lastRow}");
        $sheet->getStyle("A5:A{$lastRow}")->getNumberFormat()->setFormatCode('dd mmm yyyy');
        $sheet->getStyle("E5:E{$lastRow}")->getNumberFormat()->setFormatCode('"Rp" #,##0');
        foreach (['A' => 17, 'B' => 20, 'C' => 40, 'D' => 20, 'E' => 18] as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }
        $sheet->getTabColor()->setRGB('D39A59');
    }

    private function factorForStore(float|array $factor, int|string|null $storeId): float
    {
        return is_array($factor) ? (float) ($factor[(int) $storeId] ?? 1) : $factor;
    }

    private function factorLabel(float|array $factor): string
    {
        return is_array($factor)
            ? 'Non-riil (persentase per cabang)'
            : 'Non-riil ('.round($factor * 100, 2).'%)';
    }

    private function styleTitleRows(Worksheet $sheet, string $range): void
    {
        $sheet->getStyle($range)->applyFromArray([
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '465D8B']],
            'font' => ['bold' => true, 'size' => 15, 'color' => ['rgb' => 'FFFFFF']],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(30);
        $sheet->getStyle('A2')->getFont()->setColor(new Color('74819A'));
    }

    private function styleHeader(Worksheet $sheet, string $range): void
    {
        $sheet->getStyle($range)->applyFromArray([
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'E8EDF7']],
            'font' => ['bold' => true, 'color' => ['rgb' => '465D8B']],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
            'borders' => ['bottom' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'CBD5E5']]],
        ]);
        $sheet->getRowDimension((int) preg_replace('/\D/', '', explode(':', $range)[0]))->setRowHeight(24);
    }
}
