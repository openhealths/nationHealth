import {
    ActivityIcon,
    BookIcon,
    Button,
    ClockIcon,
    Dropdown,
    DropdownItem,
    FileTextIcon,
    HospitalBedIcon,
    IdCardIcon,
    MenuIcon,
    SettingsIcon,
    UsersIcon,
    XCircleIcon,
} from '@ui';
import { t } from '../../../lib/translations';

export function AppointmentActions() {
    return (
        <div className="flex flex-wrap gap-4">
            <Button>{t('schedule.save_changes')}</Button>
            <Dropdown
                trigger={
                    <Button variant="primary-outline">
                        {t('schedule.actions')}
                        <MenuIcon />
                    </Button>
                }
            >
                <DropdownItem icon={ClockIcon}>{t('schedule.move_to_waiting_list')}</DropdownItem>
                <DropdownItem icon={IdCardIcon}>{t('schedule.view_patient_card')}</DropdownItem>
                <DropdownItem icon={UsersIcon}>{t('schedule.start_encounter')}</DropdownItem>
                <DropdownItem icon={FileTextIcon}>{t('schedule.sign_declaration')}</DropdownItem>
                <DropdownItem icon={ActivityIcon}>{t('schedule.create_diagnostic_report')}</DropdownItem>
                <DropdownItem icon={SettingsIcon}>{t('schedule.create_procedure')}</DropdownItem>
                <DropdownItem icon={BookIcon}>{t('schedule.create_episode')}</DropdownItem>
                <DropdownItem icon={HospitalBedIcon}>{t('schedule.discharge_patient')}</DropdownItem>
                <DropdownItem icon={XCircleIcon}>{t('schedule.refuse_hospitalization')}</DropdownItem>
            </Dropdown>
            <Button variant="danger-outline">{t('schedule.cancel_visit')}</Button>
        </div>
    );
}
