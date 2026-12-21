@use('App\Enums\Composition\CompositionType')
<div>
    @livewire(
        $composition->type === CompositionType::NEWBORN ? 'composition.composition-create-newborn' : 'composition.composition-create-temp-disability',
        ['legalEntity' => legalEntity(), ($prepersonId ? 'preperson' : 'person') => $patient, 'composition' => $composition],
        key('composition-edit-' . $composition->id)
    )
</div>
