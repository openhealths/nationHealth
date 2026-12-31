export interface AppointmentService {
    /** Tells the rows apart, because the same service can be added twice */
    id: string;
    service: string;
    equipment: string;
}

export interface AppointmentChange {
    id: string;
    date: string;
    time: string;
    description: string;
    author: string;
}

export interface Appointment {
    fullName: string;
    phoneNumber: string;
    birthDate: string;
    date: string;
    startTime: string;
    endTime: string;
    doctor: string;
    location: string;
    status: string;
    type: string;
    source: string;
    request: string;
    comment: string;
    services: AppointmentService[];
    history: AppointmentChange[];
}

/** Every section of the drawer shows its part of the appointment and reports only the changed fields */
export interface AppointmentSectionProps {
    appointment: Appointment;
    onChange: (changes: Partial<Appointment>) => void;
}

// Sample data from the design until the API is ready
export const sampleAppointment: Appointment = {
    fullName: 'Волошина Світлана Геннадіївна',
    phoneNumber: '+380953334323',
    birthDate: '03.05.1996',
    date: '24.11',
    startTime: '10:00',
    endTime: '11:00',
    doctor: 'Кардіолог Лелека О.Ю.',
    location: 'Амбулаторія №1, каб. 111',
    status: 'Заплановано',
    type: 'Повторне звернення',
    source: 'Адміністратор',
    request: '№1244 від 03.05.2026',
    comment: 'Пацієнт небезпечний',
    services: [
        { id: '1', service: 'consultation', equipment: '' },
        { id: '2', service: 'ultrasound', equipment: 'versana' },
    ],
    history: [
        {
            id: '1',
            date: '24.11',
            time: '10:00',
            description: 'Створено запис на прийом',
            author: 'Адміністратор Іващенко О.М.',
        },
        {
            id: '2',
            date: '24.11',
            time: '11:00',
            description: 'Змінено дату та час запису',
            author: 'Адміністратор Іващенко О.М.',
        },
    ],
};
