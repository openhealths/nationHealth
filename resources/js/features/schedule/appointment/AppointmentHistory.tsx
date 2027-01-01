import { CardRow, Fieldset } from '@ui';
import { t } from '../../../lib/translations';
import type { AppointmentSectionProps } from './appointment';

export function AppointmentHistory({ appointment }: Pick<AppointmentSectionProps, 'appointment'>) {
    return (
        <Fieldset legend={t('schedule.history')}>
            <div className="space-y-4">
                {appointment.history.map((change) => (
                    <CardRow key={change.id}>
                        <div className="font-semibold lg:w-36">
                            {change.date} | {change.time}
                        </div>
                        <div className="lg:flex-1">{change.description}</div>
                        <div className="lg:flex-1">{change.author}</div>
                    </CardRow>
                ))}
            </div>
        </Fieldset>
    );
}
