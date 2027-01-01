import { useState } from 'react';
import { Drawer } from '@ui';
import { t } from '../../../lib/translations';
import { sampleAppointment } from './appointment';
import type { Appointment } from './appointment';
import { AppointmentActions } from './AppointmentActions';
import { AppointmentDetails } from './AppointmentDetails';
import { AppointmentHistory } from './AppointmentHistory';
import { AppointmentPatient } from './AppointmentPatient';
import { AppointmentServices } from './AppointmentServices';
import { AppointmentTime } from './AppointmentTime';

interface AppointmentDrawerProps {
    open: boolean;
    onClose: () => void;
}

export function AppointmentDrawer({ open, onClose }: AppointmentDrawerProps) {
    const [appointment, setAppointment] = useState(sampleAppointment);
    const { fullName, birthDate } = sampleAppointment;

    function update(changes: Partial<Appointment>) {
        setAppointment((current) => ({ ...current, ...changes }));
    }

    return (
        <Drawer
            open={open}
            onClose={onClose}
            title={`${t('schedule.appointment')} - ${fullName}, ${birthDate} ${t('schedule.born')}`}
        >
            <div className="space-y-10">
                <AppointmentPatient appointment={appointment} onChange={update} />
                <AppointmentTime appointment={appointment} />
                <AppointmentDetails appointment={appointment} onChange={update} />
                <AppointmentServices appointment={appointment} onChange={update} />
                <AppointmentHistory appointment={appointment} />
                <AppointmentActions />
            </div>
        </Drawer>
    );
}
