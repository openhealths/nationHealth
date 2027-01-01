import { useState } from 'react';
import { Button } from '@ui';
import { AppointmentDrawer } from '../features/schedule/appointment/AppointmentDrawer';
import { t } from '../lib/translations';

export function SchedulePage() {
    const [isAppointmentOpen, setIsAppointmentOpen] = useState(false);

    return (
        <div className="form shift-content">
            {/* Until the calendar is ready: a click on an appointment there will open the drawer */}
            <Button onClick={() => setIsAppointmentOpen(true)}>{t('schedule.view_appointment')}</Button>

            <AppointmentDrawer open={isAppointmentOpen} onClose={() => setIsAppointmentOpen(false)} />
        </div>
    );
}
