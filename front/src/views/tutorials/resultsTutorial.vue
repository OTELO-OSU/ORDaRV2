<template>
    <v-container fluid class="py-8">

        <v-card-title class="text-h5">1. Start a search</v-card-title>
        <v-card-text>
            click on the ORDaRv2 logo on the left in the navigation bar to access the home page.
            <p>Start a search from either any of the home page tabs or from the subscription or from one of the dataset pages.</p>
        </v-card-text>
        <v-card variant="outlined" class="mb-2">
            <v-img src="/tutorials/searchTuto/1.jpg"/>
        </v-card>

        <v-card-title class="text-h5">2. Info about the datasets</v-card-title>
        <v-card-text>
            On each card of the results you can find the title, description, scientific domain and doi of the dataset.
            <p>You will also find the authors, affiliation and the date of publication as well as the date of the sampling if available. Lastly, you can see the type of access ( open, close, embargoed).</p> 
            <p>For the authors' search you will find on the cards the name of the author as well as their affiliation and scientific domain. You can also see the number of datasets they have published and their ORCID if available.</p>
        </v-card-text>
        <v-card variant="outlined" class="mb-2">
            <v-img src="/tutorials/resultsTuto/2.jpg"/>
        </v-card>

        <v-card-title class="text-h5">3. Go through the pages of the results</v-card-title>
        <v-card-text>
            <p>Navigate through the pages of the search results to find the information you need.</p>
            <p>On top  of the results you see the total number. There are 10 results per page you can scroll through.</p>
        </v-card-text>
        <v-card variant="outlined" class="mb-2">
            <v-img src="/tutorials/resultsTuto/3.jpg"/>
        </v-card>

        <v-card-title class="text-h5">4. Sorting</v-card-title>
        <v-card-text>
            You can sort the results by choosing from the sort menu.
            <p>The default sort is by relevance.</p>
        </v-card-text>
        <v-card variant="outlined" class="mb-2">
            <v-img src="/tutorials/resultsTuto/4.jpg"/>
        </v-card>

        <v-card-title class="text-h5">5. Filters </v-card-title>
        <v-card-text>
            You can filter the results using any of the filters on the left of the page.
            <p>You can add as many filters as you want and they will be applied together. You can also remove them one by one or all at once.</p>
            <p>The "+" button allows you to see all the filters of the category.</p>
            <p>Next to each filter shows the number of results that correspond to it.</p>
        </v-card-text>
        <v-card variant="outlined" class="mb-2">
            <v-img src="/tutorials/resultsTuto/5.jpg"/>
        </v-card>

        <v-card-title class="text-h5">6. Date range filters </v-card-title>
        <v-card-text>
            You can choose the filter the datasets by their date of creation or their sampling date (this will only keep the datasets that have a sampling date). 
            <p>You can either use the slider to choose a range of dates or you can enter the dates manually in the input fields.</p>
        </v-card-text>
        <v-card variant="outlined" class="mb-2">
            <v-img src="/tutorials/resultsTuto/6.jpg"/>
        </v-card>

        <v-card-title class="text-h5">7. Map filter</v-card-title>
        <v-card-text>
            If you click on the show map button of the filters box, it will open a map on which you will be able to see all the sampling locations of the datasets in the results. 
        </v-card-text>
        <v-card variant="outlined" class="mb-2">
            <v-img src="/tutorials/resultsTuto/7.jpg"/>
        </v-card>
        <v-card-text>
            <p>You can zoom in and out of the map and click on the points to see more information about the dataset.</p>
            <p>You can also draw a rectangle on the map to only keep the datasets that have a sampling location in it.</p>
        </v-card-text>
        <v-card variant="outlined" class="mb-2">
            <v-img src="/tutorials/resultsTuto/8.jpg"/>
        </v-card>

        <v-card-title class="text-h5">8. New search button</v-card-title>
        <v-card-text>
            The new search button allows you to go back to the home page and start a new search.
        </v-card-text>
        <v-card variant="outlined" class="mb-2">
            <v-img src="/tutorials/resultsTuto/9.jpg"/>
        </v-card>

        <v-card-title class="text-h5">9. Checkbox and search bar</v-card-title>
        <v-card-text>
            You can search for a specific keyword within the results.
            <p>To do so, you need to check the checkbox titled "Search inside the current results".</p>
            <p>The new results page will have as title: [the first search] AND [the new search].</p>
        </v-card-text>
        <v-card variant="outlined" class="mb-2">
            <v-img src="/tutorials/resultsTuto/10.jpg"/>
        </v-card>

    </v-container>
</template>