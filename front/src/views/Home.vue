<template>
  <v-container fluid>

    <v-tabs v-model="tab" class="mt-2 mb-15" bg-color="tab" color="blue-darken-4" grow align-tabs="center" show-arrows>
      <v-tab value="dataset">Dataset search</v-tab>
      <v-tab value="author">Author search</v-tab>
      <v-tab value="category">Scientific Domain search</v-tab>
      <v-tab value="map">Location search</v-tab>
      <v-tab value="history">Search History</v-tab>
    </v-tabs>
    <v-tabs-window v-model="tab" class="mt-4">
      <v-tabs-window-item value="dataset">
        <v-img
          :src="logoUrl"
          alt="Logo"
          max-height="150"
          max-width="300"
          class="mx-auto mt-15 mb-10"
          contain
        ></v-img>
        <v-row align="center" justify="center">
          <v-col cols="12" sm="8" md="6">
            <div class="d-flex align-center justify-center gap-2">
              <v-menu
                v-model="showSearchInfoDialog"
                :close-on-content-click="false"
                location="bottom"
                :offset="8"
              >
                <template #activator="{ props }">
                  <v-btn v-bind="props" variant="outlined" color="primary" class="mb-5 mt-4 mr-2" style="flex-shrink: 0;">
                    tips
                  </v-btn>
                </template>

                <v-card class="search-tips-card" max-width="1000">
                  <v-card-title class="text-h6">Search Tips</v-card-title>
                  <v-card-text>
                    <p>The search bar will start a search both for exact keywords matching but also for semantic matching.</p>
                    <p>You can use <b>operators</b> to get finer control over your search results.</p>
                    <v-spacer class="my-2"></v-spacer>
                    <ul>
                      <li class="ml-4"> <b>AND</b> : The results will match both sides of the AND.</li>
                      <li class="ml-4"> <b>OR</b> : The results will match either side of the OR.</li>
                      <li class="ml-4"> <b>MINUS</b> : The results will exclude the specified term after -.</li>
                      <li class="ml-4"> <b>author(name,name2)</b> : The results will match datasets by the specified authors.</li>
                      <li class="ml-4"> <b>" "</b> : The results will match the exact phrase within the quotes without the semantic matching.</li>
                      <li class="ml-4"> <b>*</b> : This will return all the dataset from the database.</li>
                      <li class="ml-4"> <b>( )</b> : Parentheses can be used to group terms and operators to control the order of evaluation in complex queries.</li>
                    </ul>
                    <v-spacer class="my-2"></v-spacer>
                    <p>Happy searching!</p>
                  </v-card-text>
                </v-card>
              </v-menu>

              <v-form ref="searchForm" style="flex: 1;" @submit.prevent="handleSubmit">
                <v-autocomplete
                  :model-value="datasetSearchQuery"
                  v-model:search="autocompleteSearch"
                  @update:search="onDatasetSearchInput"
                  @click:clear="clearDatasetSearch"
                  :items="autocompleteItems"
                  label="Dataset Search..."
                  prepend-inner-icon="mdi-magnify"
                  variant="outlined"
                  density="comfortable"
                  autofocus
                  :rules="[rules.safeCharactersforSearch()]"
                  @click:append-inner="handleSubmit"
                  append-inner-icon="mdi-send"
                  color="primary"
                  class="mt-4"
                  style="width: 100%;"
                  :loading="autocompleteLoading"
                  no-data-text="No results found"
                  :hide-no-data="(autocompleteSearch || '').trim().length < 3"
                  clearable
                  submit-on-enter
                  @update:model-value="onDatasetAutocompleteSelect"
                  @keydown.capture="markUserKeyPressed"
                  @keydown.enter="handleSubmit"
                ></v-autocomplete>
              </v-form>
            </div>
          </v-col>
        </v-row>
      </v-tabs-window-item>

      <v-tabs-window-item value="author">
        <v-img
          :src="logoUrl"
          alt="Logo"
          max-height="150"
          max-width="300"
          class="mx-auto mt-15 mb-10"
          contain
        ></v-img>
        <v-row align="center" justify="center">
          <v-col cols="12" sm="8" md="6">
            <v-autocomplete
              :model-value="authorSearchQuery"
              v-model:search="authorAutocompleteSearch"
              @update:search="onAuthorSearchInput"
              @click:clear="clearAuthorSearch"
              :items="authorAutocompleteItems"
              label="Search by author name..."
              prepend-inner-icon="mdi-magnify"
              append-inner-icon="mdi-send"
              variant="outlined"
              density="comfortable"
              autofocus
              :rules="[rules.safeCharactersforSearch()]"
              color="primary"
              class="mt-4"
              style="width: 100%;"
              :loading="authorAutocompleteLoading"
              no-data-text="No matching authors found"
              :hide-no-data="(authorAutocompleteSearch || '').trim().length < 3"
              clearable
              submit-on-enter
              @update:model-value="onAuthorAutocompleteSelect"
              @click:append-inner="submitAuthorSearch"
              @keydown.capture="markUserKeyPressed"
              @keydown.enter.prevent.stop="submitAuthorSearch"
            ></v-autocomplete>
          </v-col>
        </v-row>
      </v-tabs-window-item>

      <v-tabs-window-item value="category">
        <v-img
          :src="logoUrl"
          alt="Logo"
          max-height="150"
          max-width="300"
          class="mx-auto mt-5 mb-10"
          contain
        ></v-img>
        <v-row class="mt-4 mx-0 mx-sm-4">
          <v-text-field
            v-model="categoryQuery"
            label="Find a categories..."
            prepend-inner-icon="mdi-magnify"
            variant="outlined"
            color="primary"
            max-width="300"
          ></v-text-field>
          <v-spacer></v-spacer>
          <v-select
            v-model="sortChoice"
            :items="sortedCategory"
            item-value="value"
            item-title="label"
            label="Sort by"
            variant="outlined"
            clearable
            class="mr-4"
            max-width="200"
          ></v-select>
        </v-row>
        <v-row v-if="filteredCategories.length === 0" justify="center" class="mt-4">
          <v-col cols="12" sm="8" md="6">
            <v-alert type="info" variant="tonal"> No category found. </v-alert>
          </v-col>
        </v-row>
        <v-chip-group v-else class="mt-4 mx-0 mx-sm-4" column>
          <v-chip
            v-for="category in filteredCategories"
            :key="category.id"
            color="primary"
            variant="outlined"
            style="cursor: pointer; transition: transform 0.3s ease; display: flex; align-items: center; justify-content: center; white-space: normal;"
            @click="onCategory(category.name)"
          >
            {{ category.name }} ({{ category.count || 0 }} datasets)
          </v-chip>
        </v-chip-group>
      </v-tabs-window-item>

      <v-tabs-window-item value="map" eager>
        <v-img
          :src="logoUrl"
          alt="Logo"
          max-height="150"
          max-width="300"
          class="mx-auto mt-5 mb-10"
          contain
        ></v-img>
        <v-row class="mt-4" align="center" justify="center" style="min-height: 520px;">

          <!-- Left: text search -->
          <v-col cols="12" md="5" class="d-flex flex-column align-center justify-center">
            <v-text-field
              label="Search a location"
              v-model="placeSearchQuery"
              :rules="[rules.safeCharactersforSearch()]"
              variant="outlined"
              color="primary"
              class="mt-4 ml-4"
              append-inner-icon="mdi-send"
              submit-on-enter
              width="100%"
              @click:append-inner="submitMapTextSearch"
              @keydown.enter.prevent="submitMapTextSearch"
            ></v-text-field>
          </v-col>

          <!-- Vertical divider with "Or" label -->
          <v-col cols="12" md="2" class="d-flex flex-column align-center justify-center">
            <v-divider vertical style="min-height: 280px;" class="d-none d-md-flex"> Or </v-divider>
          </v-col>

          <!-- Right: map -->
          <v-col cols="12" md="5">
            <div class="d-flex align-center mb-3" style="gap: 8px;">
              <v-btn
                :color="drawingMode ? 'error' : 'primary'"
                variant="tonal"
                @click="toggleDrawingMode"
              >
                <v-icon class="mr-2">{{ drawingMode ? 'mdi-close' : 'mdi-vector-rectangle' }}</v-icon>
                {{ drawingMode ? 'Cancel drawing' : 'Draw a search area' }}
              </v-btn>
            </div>
            <div ref="searchMapContainer" style="width: 100%; height: 500px; border-radius: 4px;" class="d-flex align-center justify-center"></div>
            <p v-if="drawingMode" class="text-caption text-center mt-1">
              Click or touch and drag on the map to draw a search area
            </p>
            <v-progress-linear v-if="mapSearchLoading" indeterminate color="primary" class="mt-2"></v-progress-linear>
            <v-alert v-else-if="mapSearchDone && mapSearchResults.length === 0" type="info" variant="tonal" class="mt-3">
              No datasets found in the selected area.
            </v-alert>
          </v-col>

        </v-row>
      </v-tabs-window-item>

      <v-tabs-window-item value="history">
        <v-img
          :src="logoUrl"
          alt="Logo"
          max-height="150"
          max-width="300"
          class="mx-auto mt-5 mb-10"
          contain
        ></v-img>
        <v-row justify="center" class="mt-4">
          <v-col cols="12" sm="10" md="8">
            <v-card variant="outlined">
              <v-card-title class="d-flex align-center">
                <span>Latest searches</span>
                <v-spacer></v-spacer>
                <v-btn variant="text" color="primary" size="small" @click="loadSearchHistory">Refresh</v-btn>
                <v-btn variant="text" color="error" size="small" @click="deleteSearchHistory">Delete</v-btn>
              </v-card-title>
              <v-divider></v-divider>
              <v-card-text>
                <v-alert v-if="searchHistory.length === 0" type="info" variant="tonal">
                  No searches in history yet.
                </v-alert>
                <v-list v-else lines="three">
                  <v-list-item
                    v-for="entry in searchHistory"
                    :key="entry.id"
                    class="history-item"
                    link
                    @click="redoSearchFromHistory(entry)"
                  >
                    <v-list-item-title>
                      {{ prettySearchType(entry.searchType) }} | {{ entry.query || '(empty query)' }}
                    </v-list-item-title>
                    <v-list-item-subtitle>
                      {{ formatHistoryDate(entry.dateTime) }} | {{ entry.numberOfResults }} result(s) | filtered: {{ entry.filtered ? 'yes' : 'no' }}
                    </v-list-item-subtitle>
                  </v-list-item>
                </v-list>
              </v-card-text>
            </v-card>
          </v-col>
        </v-row>
      </v-tabs-window-item>
    </v-tabs-window>

  <v-dialog v-model="showDeleteHistoryDialog" max-width="400">
    <v-card>
      <v-card-title class="d-flex justify-center">
        <v-icon class="mr-2">mdi-alert-circle</v-icon>
        Confirm Deletion
      </v-card-title>
      <v-divider></v-divider>
      <v-card-text>Are you sure you want to delete all search history?</v-card-text>
      <v-divider></v-divider>
      <v-card-actions>
        <v-spacer></v-spacer>
        <v-btn variant="text" @click="cancelDeleteSearchHistory">Cancel</v-btn>
        <v-btn color="error" variant="text" @click="confirmDeleteSearchHistory">Delete</v-btn>
      </v-card-actions>
    </v-card>
  </v-dialog>

  </v-container>
</template>

<script>
import api from '@/client/api';
import logo from "@/assets/logo.png";
import { useAuthStore } from '@/stores/authStore';
import { rules } from '@/utils/final'
import { useSnackbarStore } from '@/stores/snackbar'
import DOMPurify from 'dompurify';
import { getSearchHistory, clearSearchHistory } from '@/utils/searchHistory'

import L from 'leaflet'
import { addOpenFreeMapLayer } from '@/utils/baseLayer'
import 'leaflet/dist/leaflet.css'
import 'leaflet.markercluster';
import 'leaflet.markercluster/dist/MarkerCluster.css';
import 'leaflet.markercluster/dist/MarkerCluster.Default.css';

export default {
  name: "SearchHome",
  data() {
    return {
      tab: 'dataset',
      logoUrl: logo,
      categories: [],
      categoryQuery: "",
      sortedCategory: [
          { label: 'Name', value: 'name' },
          { label: 'Dataset count', value: 'count' },
        ],
      sortChoice: { label: 'Dataset count', value: 'count' },
      rules,
      datasetSearchQuery: "",
      globalSearchQuery: "",
      autocompleteItems: [],
      autocompleteSearch: "",
      autocompleteLoading: false,
      autocompleteTimeout: null,
      showSearchInfoDialog: false,
      // Author search state
      authorSearchQuery: "",
      authorAutocompleteItems: [],
      authorAutocompleteSearch: "",
      authorAutocompleteLoading: false,
      authorAutocompleteTimeout: null,
      showAuthorSearchInfoDialog: false,
      // Map search
      placeSearchQuery: "",
      searchMap: null,
      drawingMode: false,
      mapSearchRect: null,
      mapSearchResults: [],
      mapSearchLoading: false,
      mapSearchDone: false,
      _drawRect: null,
      _drawStartLatLng: null,
      _pointerDown: null,
      _pointerMove: null,
      _pointerUp: null,
      searchHistory: [],
      showDeleteHistoryDialog: false,
    };
  },
  computed: {
    authStore() {
      return useAuthStore();
    },
    isLoggedIn() {
      return this.authStore.accessToken;
    },
    authorsSearch() {
      return this.tab
    },
    filteredCategories() {
      const query = String(this.categoryQuery || '').trim().toLowerCase()
      if (!query) return this.categories
      return this.categories.filter((category) => {
        const name = String(category.name || '').toLowerCase()
        return name.includes(query)
      })
    },
  },
  watch: {
    sortChoice(newValue) {
      if (!newValue) return
      if (newValue === 'name') {
        this.categories.sort((a, b) => String(a.name || '').localeCompare(String(b.name || '')))
      } else if (newValue === 'count') {
        this.categories.sort((a, b) => (b.count || 0) - (a.count || 0))
      }
    },
    tab(newTab, oldTab) {
      this.cacheGlobalQueryFromTab(oldTab)
      this.applyGlobalQueryToTab(newTab)
      if (newTab === 'map') {
        this.ensureSearchMapReady()
      }
      if (newTab === 'history') {
        this.loadSearchHistory()
      }
    },
    autocompleteSearch(newValue) {
      this.onAutocompleteSearch(newValue);
    },
    authorAutocompleteSearch(newValue) {
      this.onAuthorAutocompleteSearch(newValue);
    },
  },
  methods: {
    getQueryForTab(tabName) {
      if (tabName === 'author') {
        return String(this.authorAutocompleteSearch || this.authorSearchQuery || '').trim()
      }

      if (tabName === 'dataset') {
        return String(this.autocompleteSearch || this.datasetSearchQuery || '').trim()
      }

      return ''
    },

    setGlobalSearchQuery(value) {
      this.globalSearchQuery = String(value || '')
    },

    cacheGlobalQueryFromTab(tabName) {
      if (!['dataset', 'author'].includes(tabName)) return
      this.setGlobalSearchQuery(this.getQueryForTab(tabName))
    },

    applyGlobalQueryToTab(tabName) {
      if (!['dataset', 'author'].includes(tabName)) return
      const query = String(this.globalSearchQuery || '')

      if (tabName === 'author') {
        this.authorSearchQuery = query
        this.authorAutocompleteSearch = query
      }

      if (tabName === 'dataset') {
        this.datasetSearchQuery = query
        this.autocompleteSearch = query
      }
    },

    getDatasetPopupOptions() {
      const isMobile = typeof window !== 'undefined' && window.matchMedia('(max-width: 600px)').matches
      return {
        keepInView: true,
        autoPan: true,
        autoPanPaddingTopLeft: [16, 16],
        autoPanPaddingBottomRight: [16, 16],
        maxWidth: isMobile ? 280 : 340,
        minWidth: isMobile ? 160 : 220,
        maxHeight: isMobile ? 170 : 220,
        className: 'dataset-marker-popup',
      }
    },

    buildDatasetPopupContent(dataset) {
      const title = dataset?.title || 'Untitled dataset'
      const description = dataset?.description || 'No description provided.'
      return DOMPurify.sanitize(`<div class="dataset-popup"><div class="dataset-popup__title">${title}</div><div class="dataset-popup__text">${description}</div><a class="dataset-popup__action" href="/data/show/${dataset.doi}" target="_blank" rel="noopener noreferrer">View dataset</a></div>`)
    },

    loadSearchHistory() {
      this.searchHistory = getSearchHistory()
    },

    formatHistoryDate(value) {
      if (!value) return '-'
      const date = new Date(value)
      if (Number.isNaN(date.getTime())) return '-'
      return date.toLocaleString()
    },

    prettySearchType(type) {
      const mapping = {
        dataset: 'Dataset search',
        author: 'Author search',
        category: 'Scientific domain search',
        map: 'Location search',
      }
      return mapping[String(type || '').toLowerCase()] || String(type || 'dataset')
    },

    redoSearchFromHistory(entry) {
      if (!entry || typeof entry !== 'object') return

      const type = String(entry.searchType || 'dataset').toLowerCase()
      const rawQuery = String(entry.query || '').trim()

      if (type === 'category') {
        if (!rawQuery) return
        this.$router.push({
          name: 'CategoryResults',
          params: { category: rawQuery },
          query: { historyId: entry.id },
        })
        return
      }

      if (type === 'map') {
        if (!rawQuery) return

        const query = {
          mapSearch: 'true',
          historyId: entry.id,
        }
        const latLngParts = rawQuery.split(',').map((part) => String(part).trim())
        if (latLngParts.length === 4 && latLngParts.every((part) => part !== '' && !Number.isNaN(Number(part)))) {
          query.minLat = latLngParts[0]
          query.maxLat = latLngParts[1]
          query.minLng = latLngParts[2]
          query.maxLng = latLngParts[3]
        } else {
          query.geoText = rawQuery
        }

        this.$router.push({
          name: 'SearchResults',
          query,
        })
        return
      }

      const query = {}
      if (rawQuery) {
        query.q = rawQuery
      }
      query.historyId = entry.id
      if (type === 'author') {
        query.type = 'author'
      }

      this.$router.push({
        name: 'SearchResults',
        query,
      })
    },

    ensureSearchMapReady() {
      this.$nextTick(() => {
        const initializeMap = () => {
          if (!this.$refs.searchMapContainer) return
          if (!this.searchMap) {
            this.initSearchMap()
          }
          if (this.searchMap) {
            this.searchMap.invalidateSize()
          }
        }

        setTimeout(() => {
          initializeMap()
          setTimeout(initializeMap, 0)
        }, 150)
      })
    },

    deleteSearchHistory() {
      this.showDeleteHistoryDialog = true;
    },
    confirmDeleteSearchHistory() {
      clearSearchHistory();
      this.loadSearchHistory();
      this.showDeleteHistoryDialog = false;
    },
    cancelDeleteSearchHistory() {
      this.showDeleteHistoryDialog = false;
    },

    submitAuthorSearch() {
      const query = String(this.authorSearchQuery || this.authorAutocompleteSearch || '').trim()
      const valid = this.rules.safeCharactersforSearch()(query)

      if (valid !== true) {
        const snackbar = useSnackbarStore()
        snackbar.trigger({ message: valid, color: 'error', icon: 'mdi-alert-circle' })
        return
      }

      if (!query) {
        const snackbar = useSnackbarStore()
        snackbar.trigger({ message: 'Please enter an author name.', color: 'primary', icon: 'mdi-information-outline' })
        return
      }

      this.$router.push({
        name: 'SearchResults',
        query: { q: query, type: 'author' },
      })
    },

    markUserKeyPressed() {
      this._userKeyPressed = true
      setTimeout(() => { this._userKeyPressed = false }, 0)
    },

    onDatasetAutocompleteSelect(value) {
      const selected = String(value || '').trim()
      if (!selected) return
      this.datasetSearchQuery = selected
      this.autocompleteSearch = selected
      this.setGlobalSearchQuery(selected)
      this.handleSubmit()
    },

    onDatasetSearchInput(value) {
      const typedValue = String(value || '')
      if (typedValue === '' && this.globalSearchQuery && !this._userKeyPressed) {
        // Vuetify autocomplete can emit an empty value on blur; keep the last draft.
        this.datasetSearchQuery = this.globalSearchQuery
        this.autocompleteSearch = this.globalSearchQuery
        return
      }
      this.datasetSearchQuery = typedValue
      this.autocompleteSearch = typedValue
      this.setGlobalSearchQuery(typedValue)
    },

    clearDatasetSearch() {
      this.datasetSearchQuery = ''
      this.autocompleteSearch = ''
      this.setGlobalSearchQuery('')
    },

    onAuthorAutocompleteSelect(value) {
      const selected = String(value || '').split('(')[0].trim()
      if (!selected) return
      this.authorSearchQuery = selected
      this.authorAutocompleteSearch = selected
      this.setGlobalSearchQuery(selected)
      this.submitAuthorSearch()
    },

    onAuthorSearchInput(value) {
      const typedValue = String(value || '')
      if (typedValue === '' && this.globalSearchQuery && !this._userKeyPressed) {
        // Vuetify autocomplete can emit an empty value on blur; keep the last draft.
        this.authorSearchQuery = this.globalSearchQuery
        this.authorAutocompleteSearch = this.globalSearchQuery
        return
      }
      this.authorSearchQuery = typedValue
      this.authorAutocompleteSearch = typedValue
      this.setGlobalSearchQuery(typedValue)
    },

    clearAuthorSearch() {
      this.authorSearchQuery = ''
      this.authorAutocompleteSearch = ''
      this.setGlobalSearchQuery('')
    },

    fetchCategories() {
      api
        .get("/api/category/linked")
        .then((response) => {
          this.categories = response.data.categories || [];
        })
        .catch((error) => {
          console.error("Error fetching categories:", error);
          this.categories = [];
        });
    },

    onSearch() {
      const fallbackSearch = this.authorsSearch === 'author'
        ? this.authorAutocompleteSearch
        : this.autocompleteSearch
      const activeQuery = this.authorsSearch === 'author'
        ? this.authorSearchQuery
        : this.datasetSearchQuery
      // Prefer what the user is currently typing to avoid submitting a stale selected value.
      const query = activeQuery || fallbackSearch
      if (query) {
        if (this.authorsSearch === 'author') {
          this.$router.push({
            name: "SearchResults",
            query: { q: query, type: "author" },
          });
        } else {
          this.$router.push({
            name: "SearchResults",
            query: { q: query },
          });
        }
      }
    },

    handleSubmit() {
      const fallbackSearch = this.authorsSearch === 'author'
        ? this.authorAutocompleteSearch
        : this.autocompleteSearch
      const activeQuery = this.authorsSearch === 'author'
        ? this.authorSearchQuery
        : this.datasetSearchQuery
      // Prefer what the user is currently typing to avoid validating a stale selected value.
      const query = activeQuery || fallbackSearch
      const valid = this.rules.safeCharactersforSearch()(query)
      if (valid === true) {
        if (this.authorsSearch === 'author') {
          this.onSearch()
          return
        }

        const form = this.$refs.searchForm
        if (!form || !form.validate || form.validate()) {
          this.onSearch()
        }
      } else {
        const snackbar = useSnackbarStore()
        snackbar.trigger({ message: valid, color: 'error', icon: 'mdi-alert-circle' })
      }
    },

    onCategory(category) {
      this.$router.push(
        { name: "CategoryResults", params: { category } },
        { query: { q: this.datasetSearchQuery } },
      );
    },

    onAutocompleteSearch(query) {
      const requestId = (this._datasetAutocompleteRequestId = (this._datasetAutocompleteRequestId || 0) + 1);
      const normalizedQuery = String(query || '').trim();
      if (this.authorsSearch === 'author') {
        this.autocompleteItems = [];
        this.autocompleteLoading = false;
        return;
      }
      if (this.autocompleteTimeout) {
        clearTimeout(this.autocompleteTimeout);
      }
      if (normalizedQuery.length < 3) {
        this.autocompleteItems = [];
        this.autocompleteLoading = false;
        return;
      }

      this.autocompleteLoading = true;
      this.autocompleteTimeout = setTimeout(() => {
        api
          .get("/api/autocompletion", {
            params: { q: normalizedQuery, limit: 10 }
          })
          .then((response) => {
            if (requestId !== this._datasetAutocompleteRequestId) return;
            this.autocompleteItems = response.data.suggestions || [];
            this.autocompleteLoading = false;
          })
          .catch(() => {
            if (requestId !== this._datasetAutocompleteRequestId) return;
            this.autocompleteItems = [];
            this.autocompleteLoading = false;
          });
      }, 300);
    },

    onAuthorAutocompleteSearch(query) {
      const requestId = (this._authorAutocompleteRequestId = (this._authorAutocompleteRequestId || 0) + 1)
      const normalizedQuery = String(query || '').trim()
      if (this.authorAutocompleteTimeout) {
        clearTimeout(this.authorAutocompleteTimeout)
      }

      if (normalizedQuery.length < 3) {
        this.authorAutocompleteItems = []
        this.authorAutocompleteLoading = false
        return
      }

      this.authorAutocompleteLoading = true
      this.authorAutocompleteTimeout = setTimeout(() => {
        api
          .get('/api/autocompletion/users', {
            params: { q: normalizedQuery, limit: 10 }
          })
          .then((response) => {
            if (requestId !== this._authorAutocompleteRequestId) return
            const source = Array.isArray(response.data)
              ? response.data
              : response.data?.suggestions || response.data?.users || response.data?.results || []
            const users = Array.isArray(source) ? source : []
            this.authorAutocompleteItems = users
              .map((user) => {
                const firstname = String(user?.firstname || user?.firstName || user?.given_name || '').trim()
                const lastname = String(user?.lastname || user?.lastName || user?.family_name || user?.name || '').trim()
                const fullName = [firstname, lastname].filter(Boolean).join(' ').trim()
                const orcid = (user?.orcid && user?.orcid !== 'null') ? user?.orcid : ''
                return fullName + ' (' + user?.email + ') ' + orcid
              })
              .filter(Boolean)
            this.authorAutocompleteLoading = false
          })
          .catch(() => {
            if (requestId !== this._authorAutocompleteRequestId) return
            this.authorAutocompleteItems = []
            this.authorAutocompleteLoading = false
          })
      }, 300)
    },

    async initSearchMap() {
      const container = this.$refs.searchMapContainer;
      if (!container || this.searchMap) return;
      const worldBounds = L.latLngBounds([[-90, -185], [90, 185]]);
      this.searchMap = L.map(container, {
        maxBounds: worldBounds,
        maxBoundsViscosity: 0.5,
        worldCopyJump: false,
      }).setView([20, 0], 2);
      addOpenFreeMapLayer(this.searchMap);
      this.searchMap.setMinZoom(2);

      const markers = L.markerClusterGroup(); // created once
      try {
        // With mapPoints=true the backend ignores pagination and returns every point in `points`
        const response = await api.get('/api/data/mapSearch', {
          params: { minLat: -85, maxLat: 85, minLng: -180, maxLng: 180, mapPoints: true }
        });
        const points = response.data.points || [];
        points.forEach((dataset) => {
          if (dataset.latitude == null || dataset.longitude == null) return;
          const marker = L.circleMarker([dataset.latitude, dataset.longitude], {
            radius: 6,
            fillColor: '#e65100',
            color: '#b71c1c',
            weight: 1,
            opacity: 1,
            fillOpacity: 0.8
          });
          marker.bindPopup(this.buildDatasetPopupContent(dataset), this.getDatasetPopupOptions());
          markers.addLayer(marker);
        });
      } catch (e) {
        console.error('Failed to load map points', e);
      }
      this.searchMap.addLayer(markers);
    },

    toggleDrawingMode() {
      this.drawingMode = !this.drawingMode
      if (!this.searchMap) return
      const container = this.searchMap.getContainer()

      if (this.drawingMode) {
        this.searchMap.dragging.disable()
        container.style.cursor = 'crosshair'
        container.style.touchAction = 'none'
        this._drawStartLatLng = null
        if (this._drawRect) { this._drawRect.remove(); this._drawRect = null }

        this._pointerMove = (evt) => {
          if (!this._drawStartLatLng) return
          if (evt.cancelable) evt.preventDefault()

          const currentLatLng = this.searchMap.mouseEventToLatLng(evt)
          const bounds = L.latLngBounds(this._drawStartLatLng, currentLatLng)
          if (this._drawRect) {
            this._drawRect.setBounds(bounds)
          } else {
            this._drawRect = L.rectangle(bounds, { color: '#1976d2', weight: 2, fillOpacity: 0.1 }).addTo(this.searchMap)
          }
        }

        this._pointerUp = (evt) => {
          if (evt.cancelable) evt.preventDefault()

          window.removeEventListener('pointermove', this._pointerMove)
          window.removeEventListener('pointerup', this._pointerUp)
          window.removeEventListener('pointercancel', this._pointerUp)
          container.removeEventListener('pointerdown', this._pointerDown)

          this.searchMap.dragging.enable()
          container.style.cursor = ''
          container.style.touchAction = ''
          this.drawingMode = false

          if (this._drawRect) {
            this.mapSearchRect = this._drawRect.getBounds()
            this.doMapSearch(this.mapSearchRect)
          }
        }

        this._pointerDown = (evt) => {
          if (evt.button !== undefined && evt.button !== 0) return
          if (evt.cancelable) evt.preventDefault()
          evt.stopPropagation()

          this._drawStartLatLng = this.searchMap.mouseEventToLatLng(evt)
          if (this._drawRect) { this._drawRect.remove(); this._drawRect = null }

          window.addEventListener('pointermove', this._pointerMove, { passive: false })
          window.addEventListener('pointerup', this._pointerUp, { passive: false })
          window.addEventListener('pointercancel', this._pointerUp, { passive: false })
        }

        container.addEventListener('pointerdown', this._pointerDown, { passive: false })
      } else {
        window.removeEventListener('pointermove', this._pointerMove)
        window.removeEventListener('pointerup', this._pointerUp)
        window.removeEventListener('pointercancel', this._pointerUp)
        container.removeEventListener('pointerdown', this._pointerDown)
        this.searchMap.dragging.enable()
        container.style.cursor = ''
        container.style.touchAction = ''
      }
    },

    async submitMapTextSearch() {
      const geoText = String(this.placeSearchQuery || '').trim()
      const valid = this.rules.safeCharactersforSearch()(geoText)

      if (valid !== true) {
        const snackbar = useSnackbarStore()
        snackbar.trigger({ message: valid, color: 'error', icon: 'mdi-alert-circle' })
        return
      }

      if (!geoText) {
        const snackbar = useSnackbarStore()
        snackbar.trigger({ message: 'Please enter a location.', color: 'primary', icon: 'mdi-information-outline' })
        return
      }

      this.mapSearchLoading = true
      this.mapSearchDone = false
      this.mapSearchResults = []
      try {
        const response = await api.get('/api/data/mapSearch', {
          params: { geoText }
        })
        this.mapSearchResults = response.data.datasets || response.data.results || response.data || []

        if (this.mapSearchResults.length > 0) {
          this.$router.push({
            name: 'SearchResults',
            query: {
              mapSearch: 'true',
              geoText
            }
          })
        } else {
          const snackbar = useSnackbarStore()
          snackbar.trigger({
            message: 'No datasets found for this location.',
            color: 'primary',
            icon: 'mdi-information-outline'
          })
        }
      } catch (e) {
        console.error('Map search failed', e)
        const snackbar = useSnackbarStore()
        snackbar.trigger({
          message: 'Error performing map search. Please try again.',
          color: 'error',
          icon: 'mdi-alert-circle'
        })
      } finally {
        this.mapSearchLoading = false
        this.mapSearchDone = true
      }
    },

    async doMapSearch(bounds) {
      const sw = bounds.getSouthWest()
      const ne = bounds.getNorthEast()
      this.mapSearchLoading = true
      this.mapSearchDone = false
      this.mapSearchResults = []
      try {
        const response = await api.get('/api/data/mapSearch', {
          params: {
            minLat: sw.lat,
            maxLat: ne.lat,
            minLng: sw.lng,
            maxLng: ne.lng
          }
        })
        this.mapSearchResults = response.data.datasets || response.data.results || response.data || []

        if (this.mapSearchResults.length > 0) {
          this.$router.push({
            name: 'SearchResults',
            query: {
              mapSearch: 'true',
              minLat: sw.lat,
              maxLat: ne.lat,
              minLng: sw.lng,
              maxLng: ne.lng
            }
          })
        } else {
          const snackbar = useSnackbarStore()
          snackbar.trigger({
            message: 'No datasets found in the selected area. Try drawing a different area.',
            color: 'primary',
            icon: 'mdi-information-outline'
          })
        }
      } catch (e) {
        console.error('Map search failed', e)
        const snackbar = useSnackbarStore()
        snackbar.trigger({
          message: 'Error performing map search. Please try again.',
          color: 'error',
          icon: 'mdi-alert-circle'
        })
      } finally {
        this.mapSearchLoading = false
        this.mapSearchDone = true
      }
    },
  },

  mounted() {
    this.fetchCategories();
    this.loadSearchHistory();
    this.cacheGlobalQueryFromTab(this.tab)
    this.$nextTick(() => {
      if (this.tab === 'map') {
        this.ensureSearchMapReady()
      }
    })
  },

  beforeUnmount() {
    if (this.searchMap) {
      const container = this.searchMap.getContainer()
      window.removeEventListener('pointermove', this._pointerMove)
      window.removeEventListener('pointerup', this._pointerUp)
      window.removeEventListener('pointercancel', this._pointerUp)
      container.removeEventListener('pointerdown', this._pointerDown)
      try { this.searchMap.remove() } catch (e) {}
      this.searchMap = null
    }
  },
};
</script>

<style scoped>
.history-item {
  cursor: pointer;
}

.search-tips-card {
  text-align: left;
  width: min(calc(100vw - 32px), 1000px);
  max-width: 100%;
}

:deep(.dataset-marker-popup .leaflet-popup-content) {
  margin: 10px 12px;
  width: 100%;
  max-width: 100%;
}

:deep(.dataset-popup) {
  max-height: 220px;
  display: flex;
  flex-direction: column;
  gap: 8px;
}

:deep(.dataset-popup__title) {
  font-weight: 600;
  line-height: 1.3;
  overflow-wrap: anywhere;
  word-break: break-word;
}

:deep(.dataset-popup__text) {
  flex: 1 1 auto;
  overflow: auto;
  min-height: 0;
  max-height: 140px;
  overflow-wrap: anywhere;
  word-break: break-word;
  line-height: 1.35;
}

:deep(.dataset-popup__action) {
  margin-top: auto;
  display: inline-block;
}

@media (max-width: 600px) {
  :deep(.dataset-popup) {
    max-height: 170px;
  }

  :deep(.dataset-popup__text) {
    max-height: 95px;
  }
}

</style>