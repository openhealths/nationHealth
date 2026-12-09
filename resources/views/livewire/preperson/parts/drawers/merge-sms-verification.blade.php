<x-patient.sms-verification-drawer
    model="showMergeSmsDrawer"
    idPrefix="merge"
    :phone="data_get($this->selectedAuthMethod, 'phoneNumber')"
    onBack="showMergeSmsDrawer = false; showMergeConfirmationDrawer = true"
    onResend="$wire.resendOtp().then((sent) => { if (sent) { alreadyResent = true; startTimer(); } })"
    onConfirm="$wire.approve(code).then((approved) => {
                    if (approved) {
                        $wire.$parent.$refresh();
                        showMergeSmsDrawer = false;
                        showMergeFinalConsentDrawer = true;
                    }
                })"
/>
