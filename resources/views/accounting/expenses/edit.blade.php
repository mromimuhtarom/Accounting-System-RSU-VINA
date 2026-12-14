@extends('layouts.app')
@section('content')<div class="card"><h2>Edit Pengeluaran</h2>@include('accounting.expenses.form',['action'=>\App\Support\ListNavigation::action($routePrefix . '.update',$expense),'method'=>'PUT','expense'=>$expense])</div>@endsection
