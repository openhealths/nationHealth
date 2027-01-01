@extends('layouts.app')

@section('content')
    <div
        data-react-page="SchedulePage"
        data-translations="{{ json_encode(['schedule' => __('schedule')], JSON_UNESCAPED_UNICODE) }}"
    ></div>
@endsection

@section('scripts')
    @viteReactRefresh
    @vite('resources/js/main.tsx')
@endsection
