@extends('layouts.app')

@section('content')
    <div data-react-page="SchedulePage"></div>
@endsection

@section('scripts')
    @viteReactRefresh
    @vite('resources/js/react.jsx')
@endsection
