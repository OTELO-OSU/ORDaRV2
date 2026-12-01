<template>
    <v-container fluid class="py-8">
        
        <v-card-title class="text-h5">1. Go to show page</v-card-title>
        <v-card-text>
            Click on any show or go to dataset button to access the dataset show page. You can also click on a dataset card from the result page.
        </v-card-text>
        <v-card variant="outlined" class="mb-2">
            <v-img src="/tutorials/manageTuto/1.jpg"/>
        </v-card>
        <v-card-title class="text-h5">2. Access manage dataset window</v-card-title>
        <v-card-text>
            Click on the manage dataset button.
            <p>Not all buttons present in the tutorial will be present on your page. It will depend on your user role and the dataset's status.</p>
        </v-card-text>
        <v-card variant="outlined" class="mb-2">
            <v-img src="/tutorials/manageTuto/2.jpg"/>
        </v-card>

        <v-card-title class="text-h5">3. Edit dataset</v-card-title>
        <v-card-text>
            You can edit the dataset information by clicking on the "Edit" button on the manage dataset window of the dataset show page.
            <P>This will take you to the dataset form where you can modify the dataset information and save it.</P>
            <P>If the dataset is not a draft it will create a new version. Be careful as a new major version creates a new DOI.</P>
        </v-card-text>
        <v-card variant="outlined" class="mb-2">
            <v-img src="/tutorials/manageTuto/3.jpg"/>
        </v-card>

        <v-card-title class="text-h5">4. Manage access</v-card-title>
        <v-card-text>
            If your dataset is close you can still give access to it to other users (<a href="/tutorials/6">see Look at a dataset tutorial</a>).
            <p>To revoke this access to any user you can click on the "manage access" button.</p>
            <p>This will open a window where you can see all the users that have access to your dataset, and revoke this access if needed.</p>
            <p>You will also see all the tokens that give access to your dataset without an ORDaR account. You will see the email where the token was sent</p>
            <p>In this window you can also create an access link. You will only see the name of the freshly created token as the token itself was sent to you by mail and will never be sent again.</p>
        </v-card-text>
        <v-card variant="outlined" class="mb-2">
            <v-img src="/tutorials/manageTuto/4.jpg"/>
        </v-card>
        <v-card variant="outlined" class="mb-2">
            <v-img src="/tutorials/manageTuto/5.jpg"/>
        </v-card>

        <v-card-title class="text-h5">5. Ask for delete</v-card-title>
        <v-card-text>
            <p>If you want to delete your dataset, you can ask for its deletion by clicking on the "Ask for delete" button.</p>
            <p>This will send a request to the administrators who will review it and decide whether to delete the dataset or not.</p>
        </v-card-text>
        <v-card variant="outlined" class="mb-2">
            <v-img src="/tutorials/manageTuto/6.jpg"/>
        </v-card>

        <v-card-title class="text-h5">6. Delete draft</v-card-title>
        <v-card-text>
            <p>If the dataset your are viewing is a draft, you can directly delete it by clicking on the "Delete draft" button.</p>
            <p>This will remove the draft and all associated data and cannot be undone.</p>
        </v-card-text>
        <v-card variant="outlined" class="mb-2">
            <v-img src="/tutorials/manageTuto/7.jpg"/>
        </v-card>
         <v-card-text>
            <p>You can also do it directly from your profile page in the dataset panel.</p>
        </v-card-text>
        <v-card variant="outlined" class="mb-2">
            <v-img src="/tutorials/manageTuto/8.jpg"/>
        </v-card>

    </v-container>
</template>