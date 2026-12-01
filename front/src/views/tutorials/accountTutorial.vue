<script setup lang="ts">
import { VListItemSubtitle } from 'vuetify/components';

</script>

<template>
    <v-container fluid class="py-8">

        <v-card-title class="text-h5">1. Go to Profile page </v-card-title>
        <v-card-text>
            Click on the button "PROFILE" on the right in the navigation bar to access your user page.
        </v-card-text>
        <v-card variant="outlined" class="mb-2">
            <v-img src="/tutorials/accountTuto/1.jpg"/>
        </v-card>

        <v-card-title class="text-h5">2. Edit your profile information </v-card-title>
        <v-card-text>
            Once on your profile page, you can edit your personal information, such as your name, institution, and ORCID number.
            <p>Note that your email cannot be edited.</p>
        </v-card-text>
        <v-card variant="outlined" class="mb-2">
            <v-img src="/tutorials/accountTuto/2.jpg"/>
        </v-card>

            <v-card-title class="text-h5">3. You can change your password (only if your account is not linked to any other service) </v-card-title>
        <v-card-text>
            This button will send you to a page where you will be asked for your email. Then an email will be sent to you with a link to reset your password.
        </v-card-text>
        <v-card variant="outlined" class="mb-2">
            <v-img src="/tutorials/accountTuto/3.jpg"/>
        </v-card>

        <v-card-title class="text-h5">4. You can link your account to your ORCID account from this page </v-card-title>
        <v-card-text>
            Once your ORCID account is linked, you will no longer need to enter your password.
        </v-card-text>
        <v-card variant="outlined" class="mb-2">
            <v-img src="/tutorials/accountTuto/4.jpg"/>
        </v-card>

        <v-card-title class="text-h5">5. Other information about your account </v-card-title>
        <v-card-text>
            You can see your role and if your account email was verified and if an admin approved your account. 
            <p>If you see "completed" in your role it means you have entered an institution, an ORCID number and an admin gave you a role.</p>
        </v-card-text>
        <v-card variant="outlined" class="mb-2">
            <v-img src="/tutorials/accountTuto/5.jpg"/>
        </v-card>

        <v-card-title class="text-h5">6. Find all your datasets </v-card-title>
        <v-card-text>
            You can find all the datasets you have created in the "My Datasets" section of your profile page. From there you can edit or see your datasets.
        </v-card-text>
        <v-card variant="outlined" class="mb-2">
            <v-img src="/tutorials/accountTuto/6.jpg"/>
        </v-card>

        <v-card-title class="text-h5">7. Find more datasets </v-card-title>
        <v-card-text>
            The "find more dataset" button is here to help you find other datasets for data you are an author of that could have been created before you created your account. 
            <p>With this button you can see or ask for authorship of these datasets.</p>
        </v-card-text>
        <v-card variant="outlined" class="mb-2">
            <v-img src="/tutorials/accountTuto/7.jpg"/>
        </v-card>

        <v-card-title class="text-h5">8. Subscriptions </v-card-title>
        <v-card-text>
            You can see in this section what scientific domain or author you are subscribed to. This means authors or scientific domains that will send you notifications if a related dataset is created or updated.
        </v-card-text>
        <v-card variant="outlined" class="mb-2">
            <v-img src="/tutorials/accountTuto/8.jpg"/>
        </v-card>
        <v-card-text>
            <p>You can unsubscribe to them if you want to stop receiving notifications.</p>
            <p>You can also see the authors page for an author subscription, or start a scientific domain search for a scientific domain subscription.</p>
        </v-card-text>
        <v-card variant="outlined" class="mb-2">
            <v-img src="/tutorials/accountTuto/9.jpg"/>
        </v-card>

        <v-card-title class="text-h5">9. Add subscriptions </v-card-title>
        <v-card-text>
            You can add subscriptions with the "add subscription" button. You can choose to subscribe to an author or a scientific domain.
        </v-card-text>
        <v-card variant="outlined" class="mb-2">
            <v-img src="/tutorials/accountTuto/10.jpg"/>
        </v-card>

        <v-card-title class="text-h5">10. See subscribers </v-card-title>
        <v-card-text>
            You can see the list of users that are subscribed to your account. You can click on their name to see their author page.
        </v-card-text>
        <v-card variant="outlined" class="mb-2">
            <v-img src="/tutorials/accountTuto/11.jpg"/>
        </v-card>

    </v-container>
</template>