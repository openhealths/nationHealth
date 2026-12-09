<fieldset class="fieldset form">
    <legend class="legend">
        {{ __('equipments.properties') }}
    </legend>

    @if ($context === 'view')
        @forelse ($form->properties ?? [] as $property)
            @php
                $value = $property['valueInteger'] ?? $property['valueDecimal'] ?? $property['valueBoolean'] ?? $property['valueString'] ?? null;
            @endphp

            <div class="form-row-2">
                <div class="form-group group">
                    <input
                        type="text"
                        value="{{ $dictionaries['device_properties'][$property['type']] ?? $property['type'] }}"
                        class="peer input"
                        disabled
                        readonly
                    />

                    <label class="label">
                        {{ __('equipments.property') }}
                    </label>
                </div>

                <div class="form-group group">
                    <input
                        type="text"
                        value="{{ is_bool($value) ? __($value ? 'forms.yes' : 'forms.no') : ($value ?? '—') }}"
                        class="peer input"
                        disabled
                        readonly
                    />

                    <label class="label">
                        {{ __('equipments.property_value') }}
                    </label>
                </div>
            </div>
        @empty
            <p class="text-sm text-gray-500">
                {{ __('equipments.no_properties') }}
            </p>
        @endforelse
    @else
        <div
            x-data="{
                properties: $wire.entangle('form.properties'),

                valueKeys: [
                    'valueInteger',
                    'valueDecimal',
                    'valueBoolean',
                    'valueString'
                ],

                addProperty() {
                    this.properties = [
                        ...(this.properties ?? []),
                        {
                            type: '',
                            valueString: null
                        }
                    ];
                },

                removeProperty(index) {
                    const properties = [...this.properties];

                    properties.splice(index, 1);

                    this.properties = properties.length ? properties : null;
                },

                valueType(property) {
                    return this.valueKeys.find(
                        key => property[key] !== null && property[key] !== undefined && property[key] !== ''
                    ) ?? this.valueKeys.find(
                        key => Object.hasOwn(property, key)
                    ) ?? 'valueString';
                },

                setValueType(index, valueType) {
                    this.properties[index] = {
                        type: this.properties[index].type,
                        [valueType]: null
                    };
                }
            }"
        >
            <template
                x-for="(property, index) in (properties ?? [])"
                :key="index"
            >
                <div class="relative mb-4 border-b border-gray-200 pb-4 pr-10 dark:border-gray-700">
                    <div class="form-row-2">
                        <div class="form-group group">
                            <select
                                x-model="property.type"
                                :id="`equipment-property-${index}`"
                                class="peer input-select"
                            >
                                <option value="">
                                    {{ __('forms.select') }}
                                </option>

                                @foreach ($dictionaries['device_properties'] ?? [] as $code => $name)
                                    <option value="{{ $code }}">
                                        {{ $name }}
                                    </option>
                                @endforeach
                            </select>

                            <label
                                :for="`equipment-property-${index}`"
                                class="label"
                            >
                                {{ __('equipments.property') }}
                            </label>
                        </div>

                        <div class="form-group group">
                            <select
                                :value="valueType(property)"
                                @change="setValueType(index, $event.target.value)"
                                :id="`equipment-property-type-${index}`"
                                class="peer input-select"
                            >
                                @foreach (__('equipments.property_value_types') as $key => $label)
                                    <option value="{{ $key }}">
                                        {{ $label }}
                                    </option>
                                @endforeach
                            </select>

                            <label
                                :for="`equipment-property-type-${index}`"
                                class="label"
                            >
                                {{ __('equipments.property_value_type') }}
                            </label>
                        </div>
                    </div>

                    <div class="form-row-2">
                        <div class="form-group group">
                            <template x-if="valueType(property) === 'valueInteger'">
                                <input
                                    x-model.number="property.valueInteger"
                                    type="number"
                                    step="1"
                                    :id="`equipment-property-value-${index}`"
                                    placeholder=" "
                                    class="peer input"
                                />
                            </template>

                            <template x-if="valueType(property) === 'valueDecimal'">
                                <input
                                    x-model.number="property.valueDecimal"
                                    type="number"
                                    step="any"
                                    :id="`equipment-property-value-${index}`"
                                    placeholder=" "
                                    class="peer input"
                                />
                            </template>

                            <template x-if="valueType(property) === 'valueBoolean'">
                                <select
                                    x-model.boolean="property.valueBoolean"
                                    :id="`equipment-property-value-${index}`"
                                    class="peer input-select"
                                >
                                    <option value="">
                                        {{ __('forms.select') }}
                                    </option>

                                    <option value="true">
                                        {{ __('forms.yes') }}
                                    </option>

                                    <option value="false">
                                        {{ __('forms.no') }}
                                    </option>
                                </select>
                            </template>

                            <template x-if="valueType(property) === 'valueString'">
                                <input
                                    x-model="property.valueString"
                                    type="text"
                                    maxlength="255"
                                    :id="`equipment-property-value-${index}`"
                                    placeholder=" "
                                    class="peer input"
                                />
                            </template>

                            <label
                                :for="`equipment-property-value-${index}`"
                                class="label"
                            >
                                {{ __('equipments.property_value') }}
                            </label>
                        </div>
                    </div>

                    <button
                        type="button"
                        @click.prevent="removeProperty(index)"
                        title="{{ __('equipments.remove_property') }}"
                        class="absolute right-0 top-3 text-gray-400 transition-colors hover:text-red-500"
                    >
                        @icon('delete', 'w-6 h-6')
                    </button>
                </div>
            </template>

            <button
                type="button"
                @click.prevent="addProperty()"
                class="item-add"
            >
                {{ __('equipments.add_property') }}
            </button>

            @error('form.properties')
                <p class="text-error">{{ $message }}</p>
            @enderror

            @foreach ($form->properties ?? [] as $index => $property)
                @error("form.properties.$index")
                    <p class="text-error">{{ $message }}</p>
                @enderror

                @error("form.properties.$index.type")
                    <p class="text-error">{{ $message }}</p>
                @enderror

                @foreach (['valueInteger', 'valueDecimal', 'valueBoolean', 'valueString'] as $field)
                    @error("form.properties.$index.$field")
                        <p class="text-error">{{ $message }}</p>
                    @enderror
                @endforeach
            @endforeach
        </div>
    @endif
</fieldset>