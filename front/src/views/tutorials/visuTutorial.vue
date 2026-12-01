<template>
    <v-container fluid class="py-8">
        
        <v-card-title class="text-h5">1. Go to the visualization page</v-card-title>
        <v-card-text>
            Click on any dataset search result card to access the visualization page of the dataset. 
        </v-card-text>
        <v-card variant="outlined" class="mb-2">
            <v-img src="/tutorials/resultsTuto/2.jpg"/>
        </v-card>

        <v-card-title class="text-h5">2. Page layout</v-card-title>
        <v-card-text>
            The page is divided into 2 main sections. 
            <p>The first section contains all the information about the actual dataset you wanted to see.</p>
            <p>The second section contains suggestions of dataset that are similar to the one you are currently viewing.</p>
        </v-card-text>
        <v-card variant="outlined" class="mb-2">
            <v-img src="/tutorials/visuTuto/2.jpg"/>
        </v-card>

         <v-card-title class="text-h5">3. Header </v-card-title>
        <v-card-text>
            In the metadata header you can find the title and subtitle of the dataset (1).
            <p>You can also see the view count (2) of the dataset. as well as its DOI (3).</p>
            <p>Next to the view count you can find the button to share your dataset with others (4)</p>
            <p>You can share the dataset on LinkedIn or by email.</p>
            <p>If you click on the DOI icon it will open a pop up with the full doi link that you can either copy or directly click to open in a new tab.</p>
            <p>You can also see the dataset description (5) and other basic informations. (6)</p>
            <p>Clicking on the license logo will take you to the Creative Commons documentation about this license.</p>
            <p>You can click on the citation DOI to open the DOI link.</p>
            <p>If you click on a keyword or a scientific domain it will start a new search about that keyword or scientific domain.</p>
            <p>Lastly, you can find if the dataset was peer-reviewed (7) or not and its access type as a lock icon (8).</p>
            <p>Hover over the lock or the review badge to get more information about them.</p>
        </v-card-text>
        <v-card variant="outlined" class="mb-2">
            <v-img src="/tutorials/visuTuto/3.jpg"/>
        </v-card>

        <v-card-title class="text-h5">4. Metadata content</v-card-title>
        <v-card-text>
            Click on the panel title to open them and see what information it contains.
            <p>Clicking on an author's name will open the author's page and clicking on their ORCID icon will open their ORCID page.</p>
            <p>To see all the items in the lists that contain more than 3, click on "show all"</p>
        </v-card-text>
        <v-card variant="outlined" class="mb-2">
            <v-img src="/tutorials/visuTuto/4.jpg"/>
        </v-card>
        <v-card variant="outlined" class="mb-2">
            <v-img src="/tutorials/visuTuto/5.jpg"/>
        </v-card>

        <v-card-title class="text-h5">5. Data content</v-card-title>
        <v-card-text>
            In the data content section you can find the files, the measurements of the dataset and its sampling point as a map.
            <p>In the files panel, you will find a list of the files and for each, you will find their names, the hash of their content, the number of downloads.</p>
            <p>For each file you can click on the arrow to download them or the eye to visualize them in a pop up window. In the eye is greyed out; it means that you cannot visualize them.</p>
            <p>The hash of the file may appear only after you download it.</p>
        </v-card-text>
        <v-card variant="outlined" class="mb-2">
            <v-img src="/tutorials/visuTuto/6.jpg"/>
        </v-card>
        <v-card-text>
            Click on the Sampling Points Map panel to open it (it may not appear if the dataset doesn't contain any sampling points).
            <p>On the map, you can click the markers to get more information.</p>
        </v-card-text>
        <v-card variant="outlined" class="mb-2">
            <v-img src="/tutorials/visuTuto/7.jpg"/>
        </v-card>

        <v-card-title class="text-h5">6. Buttons</v-card-title>
        <v-card-text>
            Under the header of the different content sections you can find buttons.
            <p>The first one is to navigate through the different versions of the dataset. This will display in orange all the information that was modified between the different versions.</p>
            <p>You can also access this feature by clicking on the version in the basic information of the dataset.</p>
        </v-card-text>
        <v-card variant="outlined" class="mb-2">
            <v-img src="/tutorials/visuTuto/8.jpg"/>
        </v-card>
        <v-card-title class="text-h5">7. Download buttons</v-card-title>
        <v-card-text>
            <p>The third button allows you to download all the dataset files as a zip file. It can be absent if the dataset is closed</p>
            <p>The last one is to download the metadata. This will open a pop up where you can choose the format of the metadata you want to download.</p>
        </v-card-text>
        <v-card variant="outlined" class="mb-2">
            <v-img src="/tutorials/visuTuto/9.jpg"/>
        </v-card>
        <v-card-title class="text-h5">8. Access button</v-card-title>
        <v-card-text>
            <p>The second button can be two different buttons, depending of whether you have the rights or not.</p>
            <p>This button can be an empty space if you already have access to the dataset or if the dataset is open access</p>
            <p>It can be a button to request access to the author of the dataset</p>
            <p>Doing so will either grant you access when you are connected or create a token.</p>
            <p>If you don't have an account you will receive a link with the token to access the dataset even without an account.</p>
            <p>Please remember that asking for access without an account will share your email with all the authors of the dataset.</p>
        </v-card-text>
        <v-card variant="outlined" class="mb-2">
            <v-img src="/tutorials/visuTuto/10.jpg"/>
        </v-card>
        <v-card-title class="text-h5">9. Management button</v-card-title>
        <v-card-text>
            <p>It can be a button to open a management window that contains a lot more buttons.</p>
        </v-card-text>
        <v-card variant="outlined" class="mb-2">
            <v-img src="/tutorials/manageTuto/2.jpg"/>
        </v-card>

        <v-card-title class="text-h5">10. Management window</v-card-title>
        <v-card-text>
            In the window that open when clicking on the manage dataset button you can find all the actions you can do on the dataset.
            <p>You will also have the possibility to edit it and manage the other user access to it.</p>
            <p>If you are a reviewer with the same scientific domain as the dataset and are not the author, you will have the possibility to review or deny the review of the dataset. <a href="/tutorials/8"> (see The reviews system tutorial) </a></p>
            <p>Lastly if you are the author of the dataset, you can ask an admin to delete it (or directly delete it if the dataset is still a draft. This action is irreversible).</p>
            <p>If you are an admin you will have the button to delete the dataset.</p>
            <p><a href="/tutorials/5">See the tutorial How to manage your dataset for more informations.</a></p>
        </v-card-text>
        <v-card variant="outlined" class="mb-2">
            <v-img src="/tutorials/visuTuto/11.jpg"/>
        </v-card>

        <v-card-title class="text-h5">11. Similar datasets</v-card-title>
        <v-card-text>
            The last section is a list of datasets that are similar to the one you are visualizing. It is based on the similarity of the metadata of the datasets.
            <p>Click on the card of the dataset to open its visualization page.</p>
        </v-card-text>
        <v-card variant="outlined" class="mb-2">
            <v-img src="/tutorials/visuTuto/12.jpg"/>
        </v-card>

    </v-container>
</template>