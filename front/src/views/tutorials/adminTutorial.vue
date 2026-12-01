<template>
    <v-container fluid class="py-8"> 
        
    <v-card-title class="text-h5">1. Go to the admin dashboard</v-card-title>
    <v-card-text>
        Click on the "admin" button on the right in the navigation bar to access the admin dashboard.
    </v-card-text>
    <v-card variant="outlined" class="mb-2">
        <v-img src="/tutorials/adminTuto/1.jpg"/>
    </v-card>

    <v-card-title class="text-h5">2. Notifications</v-card-title>
    <v-card-text>
        You will receive notifications when a new user is created to let you know you need to perform an action.
        <p>You will see the number of user that recquire an action next the to header button. This number will disappear once you go to the admin page.</p>
    </v-card-text>
    <v-card variant="outlined" class="mb-2">
        <v-img src="/tutorials/adminTuto/2.jpg"/>
    </v-card>

    <v-card-title class="text-h5">3. User management</v-card-title>
    <v-card-text>
        In the user tab, you can search for a user and see most of their information.
        <p>Admin Approved means the admin has already verified them.</p>
        <p>You can see both the role they requested and the role they were granted (or if they have no role).</p>
    </v-card-text>
    <v-card variant="outlined" class="mb-2">
        <v-img src="/tutorials/adminTuto/3.jpg"/>
    </v-card>
    <v-card-text>
        <p>You can see the definition of each role in the description of the role at the top of the panel.</p>
    </v-card-text>
    <v-card variant="outlined" class="mb-2">
        <v-img src="/tutorials/adminTuto/4.jpg"/>
    </v-card>
    <v-card-text>
        <p>You can perform multiple actions like approve them. You need to approve the user for them to be able to log in to ORDaR.</p>
        <p>You can also change their role. This will open a pop-up where you can select the new role for the user.</p>
        <p>You can also delete the user if you don't want them to be able to log in to ORDaR.</p>
    </v-card-text>
    <v-card variant="outlined" class="mb-2">
        <v-img src="/tutorials/adminTuto/5.jpg"/>
    </v-card>
    <v-card-text>
        <p>You can sort the user by an information by clicking on the column (if an arrow appear). </p>
        <p>This will sort the information in alphabetical order, except for the role and "admin approved" sorting.</p>
        <p>By default, the users are sorted by their last name.</p>
    </v-card-text>
    <v-card variant="outlined" class="mb-2">
        <v-img src="/tutorials/adminTuto/6.jpg"/>
    </v-card>
    <v-card-text>
        <p>You can filter users with the search bar.</p>
        <p>It will match your query with the last name, first name, and email.</p>
    </v-card-text>
    <v-card variant="outlined" class="mb-2">
        <v-img src="/tutorials/adminTuto/7.jpg"/>
    </v-card>

    <v-card-title class="text-h5">4. Scientific domain management</v-card-title>
    <v-card-text>
        The scientific domain and ror update tab are only available to the admin role.
        <p>You will receive notifications when a user requests a new scientific domain.</p>
        <p>In the scientific domain tab, you can see the list of all the scientific domains that exist in ORDaR.</p>
    </v-card-text>
    <v-card variant="outlined" class="mb-2">
        <v-img src="/tutorials/adminTuto/8.jpg"/>
    </v-card>
    <v-card-text>
        <p>From this tab you can edit a scientific domain (this will edit all the datasets that use this scientific domain)</p>
    </v-card-text>
    <v-card variant="outlined" class="mb-2">
        <v-img src="/tutorials/adminTuto/9.jpg"/>
    </v-card>
    <v-card-text>
        <p>You can sort the domain by name if you click on the name column.</p>
    </v-card-text>
    <v-card variant="outlined" class="mb-2">
        <v-img src="/tutorials/adminTuto/10.jpg"/>
    </v-card>
    <v-card-text>
        <p>You can also add a new scientific domain. This will open a pop-up where you can enter the name of the new scientific domain.</p>
    </v-card-text>
    <v-card variant="outlined" class="mb-2">
        <v-img src="/tutorials/adminTuto/11.jpg"/>
    </v-card>
    <v-card-title class="text-h5">5. ROR management</v-card-title>
    <v-card-text>
        You will receive notifications if a ROR needs to be updated or if there was an error in the update ror script.
        <p>In the ROR tab, you can see the list of all the RORs that need updating.</p>
        <p>You can also see all the entities present in the database exactly the same way you can with the scientific domains.</p>
    </v-card-text>
    <v-card variant="outlined" class="mb-2">
        <v-img src="/tutorials/adminTuto/12.jpg"/>
    </v-card>
    <v-card-text>
        <p>From this tab you can update a ROR or delete the suggested update.</p>
        <p>You can also manage the entity the same way it is done for the scientific domains.</p>
    </v-card-text>
    <v-card variant="outlined" class="mb-2">
        <v-img src="/tutorials/adminTuto/13.jpg"/>
    </v-card>
    <v-card-text>
        <p>You can start the command that will search for possible ROR updates.</p>
    </v-card-text>
    <v-card variant="outlined" class="mb-2">
        <v-img src="/tutorials/adminTuto/14.jpg"/>
    </v-card>
    </v-container>
</template>