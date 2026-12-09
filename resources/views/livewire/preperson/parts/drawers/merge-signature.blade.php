<x-signature-drawer
    model="showMergeSignatureDrawer"
    method="sign"
    onCancel="
        showMergeSignatureDrawer = false;
        showMergeFinalConsentDrawer = true;
    "
/>
