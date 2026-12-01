<template>
    <v-container fluid class="py-8">
    <v-card-title class="text-h5">1. Go to add dataset page</v-card-title>
    <v-card-text>
        Click on the "Add dataset" button on the right in the navigation bar to access the add dataset form.
        <p>If you cannot access the page, verify in your profile page that you have filled in your affiliation and ORCID number and that you have "completed" in your role as well as another role.</p>
        <p>If you have entered your affiliation but you don't see any roles you must wait for an admin to give you one.</p>
        <p><a href="/tutorials/4">See the tutorial How to manage your account for more informations.</a></p>
    </v-card-text>
    <v-card variant="outlined" class="mb-2">
        <v-img src="/tutorials/addTuto/1.jpg"/>
    </v-card>
    
    <v-card-title class="text-h5">2. The Form </v-card-title>
    <v-card-text>
        You will need to fill in the form before submitting the dataset. 
        <p>Some of the fields are mandatory, and you will not be able to submit the dataset until they are filled in.</p>
        <p>You can see how many of the mandatory fields you already filled in the gauge on the right of the panel.</p>
        <p>Some fields will have default values, but you can change as needed.</p>
    </v-card-text>
    <v-card variant="outlined" class="mb-2">
        <v-img src="/tutorials/addTuto/2.jpg"/>
    </v-card>

    <v-card-title class="text-h5">3. Instructions</v-card-title>
    <v-card-text>
        You can find the instructions at the top of the page. Make sure you read them carefully before submitting your dataset.
    </v-card-text>
    <v-card variant="outlined" class="mb-2">
        <v-img src="/tutorials/addTuto/3.jpg"/>
    </v-card>

    <v-card-title class="text-h5">4. Automatic metadata load from datasets</v-card-title>
    <v-card-text>
        You can start an automatic metadata load by clicking on the "find template" button. 
    </v-card-text>
    <v-card variant="outlined" class="mb-2">
        <v-img src="/tutorials/addTuto/4.jpg"/>
    </v-card>
     <v-card-text>
        <p>This will open a window where you will be able to choose the metadata source.</p>
    </v-card-text>
    <v-card variant="outlined" class="mb-2">
        <v-img src="/tutorials/addTuto/5.jpg"/>
    </v-card>
     <v-card-text>
        <p>When you have selected a metadata source, you will be able to choose between what you already have in your form and what the metadata source has.</p>
        <p>You can then choose which one you want to keep for each field.</p>
    </v-card-text>
    <v-card variant="outlined" class="mb-2">
        <v-img src="/tutorials/addTuto/6.jpg"/>
    </v-card>

    <v-card-title class="text-h5">5. Automatic metadata load from template</v-card-title>
    <v-card-text>
        <p>If you choose to use a template, you can export a template from the datasets of the two other tabs.</p>
        <p>This will download on your computer a json file that contains all the metadata. You can modify this json file as needed.</p>
    </v-card-text>
    <v-card variant="outlined" class="mb-2">
        <v-img src="/tutorials/addTuto/7.jpg"/>
    </v-card>
    <v-card-text>
        <p>You can then import the template with the last tab. Once you have imported the json file, the metadata will be loaded in your form.</p>
    </v-card-text>
    <v-card variant="outlined" class="mb-2">
        <v-img src="/tutorials/addTuto/8.jpg"/>
    </v-card>

    <v-card-title class="text-h5">6. Automatic draft save</v-card-title>
    <v-card-text>
        Your progress will be automatically saved as you fill in the form. You can come back to your draft at any time to continue editing from your profile page.
        <p>You can still save draft manually with the "save draft" button.</p>
    </v-card-text>
    <v-card variant="outlined" class="mb-2">
        <v-img src="/tutorials/addTuto/9.jpg"/>
    </v-card>

    
    <v-card-title class="text-h5">7. Author auto complete</v-card-title>
    <v-card-text>
        As you start typing an author's information, a list of suggested authors will appear. Select an author from the list to add them to the form.
        <p>In the Contributors panel, you can also add other contributors. All fields for these contributors are optional.</p>
    </v-card-text>
    <v-card variant="outlined" class="mb-2">
        <v-img src="/tutorials/addTuto/10.jpg"/>
    </v-card>

    <v-card-title class="text-h5">7. Keywords auto complete</v-card-title>
    <v-card-text>
        As you start typing a keyword, a list of suggested keywords will appear. Select a keyword from the list to add it to the form.
        <p>You can also find keyword suggestions based on the title, subtitle and description by clicking on the "suggest keywords" button.</p>
        <p>From the window that opens you can click to add/remove the keywords from your dataset.</p>
        <p>Submission waits for title, keyword and file-name verification. If verification fails or the values change during the check, retry submission.</p>
    </v-card-text>
    <v-card variant="outlined" class="mb-2">
        <v-img src="/tutorials/addTuto/11.jpg"/>
    </v-card>
    <v-card variant="outlined" class="mb-2">
        <v-img src="/tutorials/addTuto/12.jpg"/>
    </v-card>
    </v-container>
</template>