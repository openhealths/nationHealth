import { Fieldset, FormField, Input } from '@ui';
import { t } from '../lib/translations';

// Sample data from the design until the API is ready
const patient = {
    fullName: 'Волошина Світлана Геннадіївна',
    phoneNumber: '+380953334323',
    birthDate: '03.05.1996',
};

export function SchedulePage() {
    return (
        <div className="form shift-content">
            <Fieldset legend={t('schedule.patient')}>
                <div className="form-row-2">
                    <FormField label={t('schedule.patient_full_name')}>
                        <Input value={patient.fullName} readOnly />
                    </FormField>
                    <span className="self-center justify-self-start rounded-md bg-green-100 px-2.5 py-0.5 text-xs font-medium text-green-800">
                        {t('schedule.found_in_ehealth')}
                    </span>
                    <FormField label={t('schedule.patient_phone_number')}>
                        <Input value={patient.phoneNumber} readOnly />
                    </FormField>
                    <FormField label={t('schedule.patient_birth_date')}>
                        <Input value={patient.birthDate} readOnly />
                    </FormField>
                </div>

                <button type="button" className="button-primary">
                    {t('schedule.change_patient')}
                </button>
            </Fieldset>
        </div>
    );
}
