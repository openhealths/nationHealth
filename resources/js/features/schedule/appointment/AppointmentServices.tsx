import { Button, Combobox, Fieldset, FormField, Select, TrashIcon } from '@ui';
import { t } from '../../../lib/translations';
import type { AppointmentSectionProps, AppointmentService } from './appointment';

// Sample data from the design until the API is ready
const serviceOptions = [
    { value: 'consultation', label: 'Консультація терапевта, 800 грн' },
    { value: 'ultrasound', label: 'УЗД органів черевної порожнини, 900 грн' },
];
const equipmentOptions = [{ value: 'versana', label: 'УЗД апарат GE Versana balance #1204511' }];

export function AppointmentServices({ appointment, onChange }: AppointmentSectionProps) {
    const { services } = appointment;

    function add() {
        onChange({ services: [...services, { id: crypto.randomUUID(), service: '', equipment: '' }] });
    }

    function update(id: string, changes: Partial<AppointmentService>) {
        onChange({ services: services.map((item) => (item.id === id ? { ...item, ...changes } : item)) });
    }

    function remove(id: string) {
        onChange({ services: services.filter((item) => item.id !== id) });
    }

    return (
        <Fieldset legend={t('schedule.services')}>
            {services.map((item) => (
                <div key={item.id} className="form-row-2">
                    <div className="flex items-end gap-3">
                        <FormField label={t('schedule.service')}>
                            <Combobox
                                options={serviceOptions}
                                value={item.service}
                                onChange={(service) => update(item.id, { service })}
                                emptyText={t('schedule.nothing_found')}
                            />
                        </FormField>
                        <Button
                            size="icon"
                            className="mb-1"
                            aria-label={t('schedule.remove_service')}
                            onClick={() => remove(item.id)}
                        >
                            <TrashIcon />
                        </Button>
                    </div>
                    <FormField label={t('schedule.equipment')}>
                        <Select
                            value={item.equipment}
                            onChange={(event) => update(item.id, { equipment: event.target.value })}
                        >
                            <option value="">{t('schedule.not_selected')}</option>
                            {equipmentOptions.map((option) => (
                                <option key={option.value} value={option.value}>
                                    {option.label}
                                </option>
                            ))}
                        </Select>
                    </FormField>
                </div>
            ))}

            <Button variant="link" onClick={add}>
                + {t('schedule.add_service')}
            </Button>
        </Fieldset>
    );
}
