import { Badge, Button, DatePicker, Fieldset, FormField, Input } from '@ui';
import { t } from '../../../lib/translations';
import type { AppointmentSectionProps } from './appointment';

export function AppointmentPatient({ appointment, onChange }: AppointmentSectionProps) {
    const today = new Date().toLocaleDateString('uk');

    return (
        <Fieldset legend={t('schedule.patient')}>
            <div className="form-row-2">
                <FormField label={t('schedule.patient_full_name')}>
                    <Input
                        value={appointment.fullName}
                        onChange={(event) => onChange({ fullName: event.target.value })}
                    />
                </FormField>
                <Badge color="green" className="self-center justify-self-start">
                    {t('schedule.found_in_ehealth')}
                </Badge>
                <FormField label={t('schedule.patient_phone_number')}>
                    <Input
                        type="tel"
                        mask="+380999999999"
                        value={appointment.phoneNumber}
                        onChange={(event) => onChange({ phoneNumber: event.target.value })}
                    />
                </FormField>
                <FormField label={t('schedule.patient_birth_date')}>
                    <DatePicker
                        value={appointment.birthDate}
                        onChange={(birthDate) => onChange({ birthDate })}
                        max={today}
                        language="uk"
                    />
                </FormField>
            </div>

            <Button>{t('schedule.change_patient')}</Button>
        </Fieldset>
    );
}
