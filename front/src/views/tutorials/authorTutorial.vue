<template>
    <v-container fluid class="py-8">
        
        <v-card-title class="text-h5">1. Go to an author's page</v-card-title>
        <v-card-text>
            Either click on a card in the results of an author's search or click on an author's name in a publication's details page to access the author's page.
        </v-card-text>
        <v-card variant="outlined" class="mb-2">
            <v-img src="/tutorials/authorTuto/1.jpg"/>
        </v-card>

        <v-card-title class="text-h5">2. Header </v-card-title>
        <v-card-text>
            In the header of the author's page, you will find the author's name, their affiliation, and scientific field.
            <p>If the author is also a reviewer, you will find a "reviewer" badge next to their name.</p>
        </v-card-text>
        <v-card variant="outlined" class="mb-2">
            <v-img src="/tutorials/authorTuto/2.jpg"/>
        </v-card>

        <v-card-title class="text-h5">3. ORCID / HAL logo</v-card-title>
        <v-card-text>
            Clicking on the ORCID logo will take you to the author's ORCID page.
            <p>Clicking on the HAL logo will take you to the HAL website and start a search with the author's person id from HAL (It is automatically retrieved from HAL using the author's orcid number).</p>
        </v-card-text>
        <v-card variant="outlined" class="mb-2">
            <v-img src="/tutorials/authorTuto/3.jpg"/>
        </v-card>

        <v-card-title class="text-h5">4. Send an email</v-card-title>
        <v-card-text>
            Clicking the "send an email" button will open a pop-up where you can write your email and the message you want to send to the author.
            <p>Know that sending this email will give your email to the author. This one will respond to your message directly by email.</p>
        </v-card-text>
        <v-card variant="outlined" class="mb-2">
            <v-img src="/tutorials/authorTuto/4.jpg"/>
        </v-card>

        <v-card-title class="text-h5">5. Subscribe</v-card-title>
        <v-card-text>
            If you click on the "subscribe" button you will receive an email every time the author publishes a new publication in ORDaRv2.
            <p>You can manage your subscriptions on your profile page in the subscriptions section (<a href="/tutorials/4">see How to manage your account tutorial</a>).</p>
            <p>You can unsubscribe from the author directly on their page.</p>
        </v-card-text>
        <v-card variant="outlined" class="mb-2">
            <v-img src="/tutorials/authorTuto/5.jpg"/>
        </v-card>

        <v-card-title class="text-h5">6. Datasets</v-card-title>
        <v-card-text>
            You can find all the datasets associated with the author on their page.
            <p>Clicking on the "show" button will take you to the dataset's page where you can find more information about the dataset and download it if it is open access.</p>
        </v-card-text>
        <v-card variant="outlined" class="mb-2">
            <v-img src="/tutorials/authorTuto/6.jpg"/>
        </v-card>

    </v-container>
</template>