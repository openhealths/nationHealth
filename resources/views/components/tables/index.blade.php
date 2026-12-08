@props([
    'columns',
    'paginator' => null,
    'tableClass' => '',
    'fieldset' => false,
])

<div {{ $attributes->class([$fieldset ? 'show-fieldset-table-wrapper' : 'index-table-wrapper']) }}>
    <table @class([$fieldset ? 'show-fieldset-table' : 'index-table', $tableClass])>
        <thead class="index-table-thead">
            <tr>
                @foreach ($columns as $column)
                    <th
                        scope="col"
                        @isset($column['ariaLabel']) aria-label="{{ $column['ariaLabel'] }}" @endisset
                        @class(['index-table-th', $column['class'] ?? ''])
                    >
                        @foreach ((array) $column['label'] as $line)
                            @unless ($loop->first)
                                <br>
                            @endunless
                            {{ $line }}
                        @endforeach
                    </th>
                @endforeach
            </tr>
        </thead>

        <tbody class="index-table-body">
            {{ $slot }}
        </tbody>
    </table>
</div>

@if ($paginator?->hasPages())
    <div class="pagination">
        {{ $paginator->links() }}
    </div>
@endif
