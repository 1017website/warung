@extends('layouts.app')
@section('title', 'Laporan')
@push('head')
<style>
    .membership-summary,
    #report-details .card-title {
        flex-wrap: wrap;
    }
    .membership-summary {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 6px 16px;
        padding-block: 14px;
    }
    .membership-summary h2 {
        margin: 0;
        font-size: 14px;
    }
    .membership-summary p {
        margin: 0;
        color: var(--muted);
        font-size: 12px;
    }
    .transaction-filter {
        display: flex;
        align-items: center;
        gap: 8px;
        width: min(100%, 360px);
    }
    .transaction-filter .search {
        min-width: 0;
    }
    .transaction-filter input {
        width: 100%;
        min-width: 0;
    }
    .transaction-filter .btn {
        flex: none;
        height: 41px;
    }
    @media screen {
        .report-payments {
            max-height: 210px;
            overflow-y: auto;
            padding-right: 6px;
        }
        .sold-products {
            max-height: min(310px, 50vh);
            overflow: auto;
        }
        .sold-products thead th {
            position: sticky;
            top: 0;
            z-index: 1;
            background: #f7f9fc;
        }
    }
</style>
@endpush
@section('content')
<div class="page-head"><div><h1>Laporan {{ $isConsolidated ? 'consolidated' : $activeStore->name }}</h1><p>{{ $canSeeNonReal ? ($isConsolidated ? 'Laporan non-riil memakai persentase masing-masing cabang.' : 'Laporan non-riil memakai '.number_format($percentage,2).'% dari laporan riil.') : 'Ringkasan kinerja periode terpilih.' }} @if($canSeeNonReal && auth()->user()->canAccess('settings'))<a href="{{ route('settings') }}#aturan-bisnis">Ubah di Pengaturan &#8594; Aturan laporan & membership</a>@endif</p></div><div class="actions">@if($canSeeNonReal)<div class="report-tabs"><a class="{{ $type==='real'?'active':'' }}" href="{{ route('reports',['type'=>'real','period'=>$period,'from'=>$from->toDateString(),'to'=>$to->toDateString()]) }}">Laporan riil</a><a class="{{ $type==='non_real'?'active':'' }}" href="{{ route('reports',['type'=>'non_real','period'=>$period,'from'=>$from->toDateString(),'to'=>$to->toDateString()]) }}">Non-riil</a></div>@endif<a class="btn btn-primary" href="{{ route('reports.export',['type'=>$type,'period'=>$period,'from'=>$from->toDateString(),'to'=>$to->toDateString()]) }}"><i class="bi bi-file-earmark-excel"></i> Unduh Excel</a><a class="btn btn-outline" href="{{ route('reports.product-sales',['paper'=>'a4','type'=>$type,'from'=>$from->toDateString(),'to'=>$to->toDateString()]) }}" target="_blank" rel="noopener"><i class="bi bi-printer"></i> Cetak produk terjual</a></div></div>
<div class="card card-pad report-filter-card"><div class="quick-periods"><a class="{{ $period==='today'?'active':'' }}" href="{{ route('reports',['type'=>$type,'period'=>'today']) }}">Hari ini</a><a class="{{ $period==='week'?'active':'' }}" href="{{ route('reports',['type'=>$type,'period'=>'week']) }}">Minggu ini</a><a class="{{ $period==='month'?'active':'' }}" href="{{ route('reports',['type'=>$type,'period'=>'month']) }}">Bulan ini</a><a class="{{ $period==='year'?'active':'' }}" href="{{ route('reports',['type'=>$type,'period'=>'year']) }}">Tahun ini</a></div><form class="custom-period-form" method="GET"><input type="hidden" name="type" value="{{ $type }}"><input type="hidden" name="period" value="custom"><div class="field"><label>Dari</label><input type="date" name="from" value="{{ $from->toDateString() }}"></div><div class="field"><label>Sampai</label><input type="date" name="to" value="{{ $to->toDateString() }}"></div><div class="field" style="align-self:end"><button class="btn btn-soft"><i class="bi bi-funnel"></i> Terapkan</button></div></form></div>
<div class="grid stats"><div class="card stat"><span class="stat-icon"><i class="bi bi-graph-up"></i></span><div class="stat-label">Omzet</div><div class="stat-value">Rp {{ number_format($sales,0,',','.') }}</div><div class="stat-note">Sebelum pemakaian deposit</div></div><div class="card stat"><span class="stat-icon"><i class="bi bi-person-badge"></i></span><div class="stat-label">Deposit terpakai</div><div class="stat-value">Rp {{ number_format($depositUsed,0,',','.') }}</div><div class="stat-note">Diklaim pada pembayaran</div></div><div class="card stat"><span class="stat-icon"><i class="bi bi-cash-stack"></i></span><div class="stat-label">Omzet &#8722; deposit</div><div class="stat-value">Rp {{ number_format($turnoverNetDeposit,0,',','.') }}</div><div class="stat-note">Penerimaan di luar deposit</div></div><div class="card stat"><span class="stat-icon"><i class="bi bi-piggy-bank"></i></span><div class="stat-label">Laba bersih</div><div class="stat-value">Rp {{ number_format($profit,0,',','.') }}</div><div class="stat-note">HPP Rp {{ number_format($cost,0,',','.') }} &#183; Pengeluaran Rp {{ number_format($expenses,0,',','.') }}{{ $tax > 0 ? ' &#183; Pajak Rp '.number_format($tax,0,',','.') : '' }}</div></div></div>
@if($tax > 0 || $service > 0)
<div class="inventory-note report-tax-note"><i class="bi bi-percent"></i><span>Omzet sudah termasuk <b>service Rp {{ number_format($service,0,',','.') }}</b> dan <b>pajak Rp {{ number_format($tax,0,',','.') }}</b>. Pajak dipisahkan dari laba karena harus disetor.</span></div>
@endif
@if($isConsolidated)
<section class="card card-pad" style="margin-bottom:16px"><div class="card-title"><div><h2>Perbandingan seluruh warung</h2><p>Bar chart dengan trendline omzet antar cabang.</p></div></div>@php($maxStore=max(1,$storeComparison->max('sales')??1))<div class="comparison-chart {{ $storeComparison->isEmpty()?'empty':'' }}">@forelse($storeComparison as $index=>$store)<div class="comparison-col"><div class="comparison-value">Rp {{ number_format($store->sales,0,',','.') }}</div><div class="comparison-bar" style="height:{{ max(4,($store->sales/$maxStore)*180) }}px"></div><b>{{ $store->store }}</b><small>{{ $store->transactions }} trx</small></div>@empty<div class="cart-empty">Belum ada data cabang pada periode ini.</div>@endforelse @if($storeComparison->count()>1)<svg class="comparison-trend" viewBox="0 0 100 100" preserveAspectRatio="none"><polyline points="@foreach($storeComparison as $i=>$store){{ ($i+.5)*(100/$storeComparison->count()) }},{{ 88-($store->sales/$maxStore)*72 }} @endforeach" fill="none" stroke="#d06b4d" stroke-width="1.5" vector-effect="non-scaling-stroke"/></svg>@endif</div></section>
@endif
<div class="grid two-col"><section class="card card-pad"><div class="card-title"><div><h2>Penjualan harian</h2><p>{{ $from->translatedFormat('d M') }} &#8211; {{ $to->translatedFormat('d M Y') }}</p></div></div>@php($maxDaily=max(1,$daily->max('total')??1))<div class="chart">@forelse($daily as $d)<div class="bar-col" title="Rp {{ number_format($d->total,0,',','.') }}"><div class="bar" style="height:{{ max(3,($d->total/$maxDaily)*88) }}%"></div><span>{{ \Carbon\Carbon::parse($d->date)->format('d/m') }}</span></div>@empty<div class="cart-empty" style="width:100%">Tidak ada data.</div>@endforelse</div></section><section class="card card-pad"><div class="card-title"><div><h2>Metode pembayaran</h2><p>Bank/provider dan deposit di-breakdown.</p></div></div><div class="list report-payments" role="region" aria-label="Metode pembayaran" tabindex="0">@forelse($payments as $pay)<div class="list-item"><span class="list-icon">{{ strtoupper(substr($pay->payment_method,0,2)) }}</span><div class="list-body"><div class="list-title">{{ strtoupper($pay->payment_method) }}{{ $pay->provider?' &#183; '.$pay->provider:'' }}</div><div class="list-sub">{{ $pay->count }} transaksi</div></div><span class="money">Rp {{ number_format($pay->total,0,',','.') }}</span></div>@empty<div class="cart-empty">Belum ada pembayaran.</div>@endforelse</div></section></div>
<div class="{{ $topups->isEmpty() ? 'grid' : 'grid two-col' }}" style="margin-top:16px">
<section class="card card-pad"><div class="card-title"><div><h2>Produk terjual</h2><p>Rangkuman produk dan qty</p></div><div class="actions"><a class="btn btn-outline btn-sm" href="{{ route('reports.product-sales',['paper'=>'a4','type'=>$type,'from'=>$from->toDateString(),'to'=>$to->toDateString()]) }}" target="_blank" rel="noopener"><i class="bi bi-file-earmark-pdf"></i> A4 / PDF</a><a class="btn btn-outline btn-sm" href="{{ route('reports.product-sales',['paper'=>'58','type'=>$type,'from'=>$from->toDateString(),'to'=>$to->toDateString()]) }}" target="_blank" rel="noopener"><i class="bi bi-receipt"></i> POS 58</a></div></div><div class="table-wrap sold-products" role="region" aria-label="Produk terjual" tabindex="0"><table><thead><tr><th>Produk</th><th>Qty</th><th>Penjualan</th></tr></thead><tbody>@forelse($productSales as $product)<tr><td>{{ $product->name }}</td><td class="money">@qty($product->quantity)</td><td class="money">Rp {{ number_format($product->sales,0,',','.') }}</td></tr>@empty<tr><td colspan="3">Belum ada data.</td></tr>@endforelse</tbody></table></div></section>
@if($topups->isEmpty())
    <section class="card card-pad membership-summary">
        <h2>Membership & deposit baru</h2>
        <p>{{ $newMembers }} member baru pada periode ini &#183; Belum ada top up.</p>
    </section>
@else
    <section class="card card-pad"><div class="card-title"><div><h2>Membership & deposit baru</h2><p>{{ $newMembers }} member baru pada periode ini</p></div></div><div class="list">@foreach($topups as $topup)<div class="list-item"><span class="list-icon"><i class="bi bi-wallet2"></i></span><div class="list-body"><div class="list-title">Top up {{ strtoupper($topup->method) }}</div><div class="list-sub">{{ $topup->count }} kali</div></div><span class="money">Rp {{ number_format($topup->total,0,',','.') }}</span></div>@endforeach</div></section>
@endif
</div>
<section id="report-details" class="card card-pad" style="margin-top:16px"><div class="card-title"><div><h2><i class="bi bi-receipt-cutoff"></i> Detail transaksi</h2><p>{{ $transactionRows->total() }} transaksi</p></div><form action="{{ route('reports') }}#report-details" method="get" class="transaction-filter">@foreach(request()->only(['period','type','from','to']) as $key => $value)
<input type="hidden" name="{{ $key }}" value="{{ $value }}">
@endforeach
<div class="search"><input name="q" aria-label="Cari invoice, kasir, atau menu" value="{{ request('q') }}" id="report-transaction-search" placeholder="Cari invoice, kasir, atau menu&#8230;"></div><button type="submit" class="btn btn-outline btn-sm">Cari</button></form></div><div class="table-wrap"><table id="report-transaction-table"><thead><tr><th>Invoice & waktu</th><th>Jenis</th><th>Kasir / member</th><th>Detail pesanan</th><th>Pembayaran</th><th>Omzet</th><th>HPP</th><th>Laba kotor</th><th></th></tr></thead><tbody>
@forelse($transactionRows as $transaction)@php($rowFactor=is_array($factor)?($factor[$transaction->store_id]??1):$factor)@php($rowCost=$transaction->items->sum(fn($item)=>$item->cost*$item->quantity)*$rowFactor)@php($rowSales=$transaction->total*$rowFactor)@php($rowProfit=$rowSales-$rowCost)<tr><td><div class="cell-main">{{ $transaction->invoice_no }}</div><div class="cell-sub">{{ $transaction->transacted_at->translatedFormat('d M Y, H:i') }}{{ $isConsolidated?' &#183; '.$transaction->store->name:'' }}</div></td><td>{{ match($transaction->service_type){'takeaway'=>'Take away','online'=>'Ojek online',default=>'Dine in'} }}</td><td><div class="cell-main">{{ $transaction->user->name }}</div><div class="cell-sub">{{ $transaction->member?->name ?? 'Pelanggan umum' }}</div></td><td><div class="report-items">@foreach($transaction->items as $item)<span class="report-item">{{ $item->product_name }} <b>&#215;@qty($item->quantity)</b></span>@endforeach</div></td><td>@if($transaction->payments->isNotEmpty())@foreach($transaction->payments as $pay)<span class="badge gray">{{ strtoupper($pay->method) }}{{ $pay->provider?' &#183; '.$pay->provider:'' }}</span>@endforeach @else<span class="badge gray">{{ strtoupper($transaction->payment_method) }}</span>@endif</td><td class="money">Rp {{ number_format($rowSales,0,',','.') }}</td><td class="money">Rp {{ number_format($rowCost,0,',','.') }}</td><td class="money report-profit">Rp {{ number_format($rowProfit,0,',','.') }}</td><td>@if($type==='real')<a class="btn btn-outline btn-sm" href="{{ route('transactions.print',$transaction) }}" target="_blank"><i class="bi bi-printer"></i></a>@endif</td></tr>
@empty<tr><td colspan="9"><div class="cart-empty">Belum ada transaksi.</div></td></tr>@endforelse
</tbody></table></div><div class="pagination">{{ $transactionRows->links() }}</div></section>
@endsection
