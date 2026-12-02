@extends('layout')

@section('content')
<div dusk="results-addons-route">
    <livewire:availability-search :entry="$entryId" :rates="true" :any-rate="true" />
    <livewire:availability-results :entry="$entryId" :rates="true" :show-extras="true" />
</div>
@endsection
