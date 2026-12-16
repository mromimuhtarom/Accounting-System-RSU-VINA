@extends('layouts.app')
@section('content')
<div class="card actions"><a class="btn primary" href="{{ \App\Support\ListNavigation::action($routePrefix . '.create', ['multiple'=>1]) }}">Input Banyak Sekaligus</a><a class="btn" href="{{ \App\Support\ListNavigation::action($routePrefix . '.create', ['multiple'=>1, 'grouped'=>1]) }}">Satu COA, Banyak Rincian</a></div><div class="card"><h2>Input Pengeluaran</h2>@include('accounting.expenses.form',['action'=>\App\Support\ListNavigation::action($routePrefix . '.store'),'method'=>'POST','expense'=>null])</div>@endsection
