import { Fieldset, FormField, Input, Select, Textarea } from '@ui';
import { t } from '../../../lib/translations';
import type { AppointmentSectionProps } from './appointment';

// Sample data from the design until the API is ready
const types = ['Повторне звернення'];
const sources = ['Адміністратор'];

export function AppointmentDetails({ appointment, onChange }: AppointmentSectionProps) {
    return (
        <Fieldset legend={t('schedule.appointment_details')}>
            <div className="form-row-2">
                <FormField label={t('schedule.appointment_status')}>
                    <Input value={appointment.status} onChange={(event) => onChange({ status: event.target.value })} />
                </FormField>
                <FormField label={t('schedule.appointment_type')}>
                    <Select value={appointment.type} onChange={(event) => onChange({ type: event.target.value })}>
                        {types.map((name) => (
                            <option key={name}>{name}</option>
                        ))}
                    </Select>
                </FormField>
                <FormField label={t('schedule.appointment_source')}>
                    <Select value={appointment.source} onChange={(event) => onChange({ source: event.target.value })}>
                        {sources.map((name) => (
                            <option key={name}>{name}</option>
                        ))}
                    </Select>
                </FormField>
                <FormField label={t('schedule.appointment_request')}>
                    <Input
                        value={appointment.request}
                        onChange={(event) => onChange({ request: event.target.value })}
                    />
                </FormField>
                <FormField label={t('schedule.comment')} className="md:col-span-2">
                    <Textarea
                        value={appointment.comment}
                        onChange={(event) => onChange({ comment: event.target.value })}
                    />
                </FormField>
            </div>
        </Fieldset>
    );
}
