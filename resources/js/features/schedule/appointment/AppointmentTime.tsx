import { Button, CardRow, Fieldset, TrashIcon } from '@ui';
import { t } from '../../../lib/translations';
import type { AppointmentSectionProps } from './appointment';

export function AppointmentTime({ appointment }: Pick<AppointmentSectionProps, 'appointment'>) {
    return (
        <Fieldset legend={t('schedule.appointment_time')}>
            <CardRow className="mb-6">
                <div className="text-xl font-semibold lg:w-60">
                    {appointment.date} | {appointment.startTime} - {appointment.endTime}
                </div>
                <div className="lg:w-56">{appointment.doctor}</div>
                <div className="lg:flex-1">{appointment.location}</div>
                <div>
                    <Button size="icon" aria-label={t('schedule.remove_time')}>
                        <TrashIcon />
                    </Button>
                </div>
            </CardRow>

            <Button>{t('schedule.choose_another_time')}</Button>
        </Fieldset>
    );
}
