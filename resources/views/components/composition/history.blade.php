@props(['url', 'label'])
<div class="self-center">
    @can('viewAny', \App\Models\MedicalEvents\Sql\Composition::class)
        <a
            href="{{ $url }}"
            target="_blank"
            rel="noopener"
            class="text-sm font-medium text-blue-600 hover:underline dark:text-blue-400"
        >
            {{ $label }}
        </a>
    @endcan
</div>
