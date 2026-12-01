<template>
  <v-container fluid class="py-6 py-sm-8 px-2 px-sm-4">
    <v-tabs v-model="authorsSearch" class="mt-2" bg-color="tab" color="blue-darken-4" grow align-tabs="center" show-arrows>
      <v-tab value="dataset">Dataset search</v-tab>
      <v-tab value="author">Author search</v-tab>
    </v-tabs>
    <v-card-title class="text-h5 text-sm-h4 text-center d-flex align-center justify-center flex-wrap px-2">
      <v-icon class="me-2">mdi-text-search</v-icon>
      <b class="results-query-text">Results for {{displayQuery.includes(':') ? '' : ':'}} {{ displayQuery.includes(',') && displayQuery.includes('location') ? removeDecimalPoints(displayQuery) : displayQuery }}</b>
    </v-card-title>
    <v-card-subtitle class="text-center mb-4">
      Browse and filter your search results, or start a new search.
    </v-card-subtitle>

    <v-row>
      <v-col cols="12" md="4" class="d-flex justify-end pb-0" v-if="authorsSearch !== 'author'">
        <v-menu
          v-model="showSearchInfoDialog"
          :close-on-content-click="false"
          location="bottom"
          :offset="8"
        >
          <template #activator="{ props }" >
            <v-btn v-bind="props" variant="outlined" color="primary" class="search-info-icon" height="48">
              search tips
            </v-btn>
          </template>

          <v-card v-if="authorsSearch !== 'author'" class="search-tips-card" max-width="1000">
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
      </v-col>
      <v-col cols="12" md="4" v-else></v-col>

      <!-- Search Bar — truly centered on screen -->
      <v-col cols="12" md="4" class="pb-0">          
          <v-form ref="searchForm" @submit.prevent="handleSubmit">
            <!-- Autocomplete in author mode -->
            <v-autocomplete
              v-if="authorsSearch === 'author'"
              :model-value="searchQuery"
              @update:model-value="onAuthorAutocompleteSelect"
              :search="autocompleteSearch"
              @update:search="onSearchInput"
              @click:clear="clearSearchInput"
              :items="autocompleteItems"
              label="Search by author name..."
              prepend-inner-icon="mdi-magnify"
              variant="outlined"
              density="comfortable"
              autofocus
              :rules="[rules.safeCharactersforSearch()]"
              @click:append-inner="handleSubmit()"
              append-inner-icon="mdi-send"
              color="primary"
              class="search-field"
              :loading="autocompleteLoading"
              no-data-text="No matching authors found"
              :hide-no-data="(autocompleteSearch || '').trim().length < 3"
              clearable
              submit-on-enter
              @keydown.enter.prevent="handleSubmit()"
              :error-messages="searchError ? [searchError] : []"
              hide-details="auto"
            ></v-autocomplete>

            <!-- Autocomplete in dataset mode -->
            <v-autocomplete
              v-else
              :model-value="searchQuery"
              @update:model-value="onDatasetAutocompleteSelect"
              :search="autocompleteSearch"
              @update:search="onSearchInput"
              @click:clear="clearSearchInput"
              :items="autocompleteItems"
              label="Search..."
              prepend-inner-icon="mdi-magnify"
              variant="outlined"
              density="comfortable"
              autofocus
              :rules="[rules.safeCharactersforSearch()]"
              @click:append-inner="handleSubmit()"
              append-inner-icon="mdi-send"
              color="primary"
              class="search-field"
              :loading="autocompleteLoading"
              no-data-text="No results found"
              :hide-no-data="(autocompleteSearch || '').trim().length < 3"
              clearable
              submit-on-enter
              @keydown.enter.prevent="handleSubmit()"
              :error-messages="searchError ? [searchError] : []"
              hide-details="auto"
            ></v-autocomplete>
          </v-form>
      </v-col>

      <v-col cols="12" md="4" class="pb-0" height="48">
        <!-- New search -->
        <v-btn
          color="#F39200"
          variant="outlined"
          @click="this.$router.push('/')"
        >
          <v-icon class="mr-1">mdi-restart</v-icon>
          New search
        </v-btn>
      </v-col>
    </v-row>
    <v-row>
      <v-col cols="12" md="4" class="pt-0"></v-col>
      <v-col cols="12" md="4" class="pt-0">
        <v-checkbox label="Search inside the current results" v-model="sameSearch"></v-checkbox>
      </v-col>
      <v-col cols="12" md="4" class="pt-0"></v-col>
    </v-row>

    <!-- Map panel -->
    <v-row v-show="mapVisible" class="mb-5" justify="center">
      <v-col cols="12" md="10">
        <v-card variant="outlined" class="mapCard">
          <v-card-title class="d-flex align-center gap-3 pb-2">
            <v-icon>mdi-map-search</v-icon>
            {{ mapSearchBounds ? 'Current search area' : 'Search on the map' }}
            <v-spacer />
          </v-card-title>
          <v-card-subtitle class="text-caption text-center mb-2">
            {{ mapSearchBounds ? 'Sampling points of all matching datasets.' : 'Draw an area on the map to filter results by location.' }}
          </v-card-subtitle>
          <v-card-text class="pa-2">
            <div ref="resultMapContainer" class="result-map-container"></div>
            <p v-if="drawingMode" class="text-caption text-center mt-1">
              Click or touch and drag on the map to draw a search area
            </p>
          </v-card-text>
          <v-card-actions class="map-actions-wrap">
            <v-btn
              :color="drawingMode ? 'error' : 'primary'"
              variant="tonal"
              size="small"
              @click="toggleResultDrawingMode"
            >
              <v-icon class="mr-1">{{ drawingMode ? 'mdi-close' : 'mdi-vector-rectangle' }}</v-icon>
              {{ drawingMode ? 'Cancel drawing' : 'Draw new area' }}
            </v-btn>
            <v-btn
              v-if="mapSearchBounds"
              color="secondary"
              variant="tonal"
              size="small"
              class="ml-2"
              @click="clearResultMapSearch"
            >
              <v-icon class="mr-1">mdi-trash-can-outline</v-icon>
              Clear map search
            </v-btn>
            <v-btn
              v-if="mapVisible"
              color="secondary"
              size="small"
              class="ml-2"
              variant="outlined"
              @click="mapVisible = false"
            >
              <v-icon class="mr-1">mdi-close</v-icon>
              Hide map
            </v-btn>
          </v-card-actions>
        </v-card>
      </v-col>
    </v-row>
    <v-divider class="opacity-35 mb-5" thickness="2" color="blue-darken-4" variant="dotted"></v-divider>

    <!-- Results and Filters -->
    <v-row class="mb-6" no-gutters>
      <!-- Mobile filters (dataset search only) -->
      <v-col v-if="searchType !== 'author'" cols="12" class="px-2 d-md-none">
        <v-expansion-panels variant="accordion" class="mobile-filters-panel">
          <v-expansion-panel>
            <v-expansion-panel-title>
              <div class="d-flex align-center">
                <v-icon class="mr-2">mdi-filter-variant</v-icon>
                Filters
              </div>
            </v-expansion-panel-title>
            <v-expansion-panel-text>
              <SearchFilters
                :facet-options="facetOptions"
                :selected-facets="selectedFacets"
                :selected-date="selectedDate"
                :start-date="startDate"
                :end-date="endDate"
                :start-sample-date="startSampleDate"
                :end-sample-date="endSampleDate"
                :map-visible="mapVisible"
                @toggle-map="mapVisible = !mapVisible"
                @toggle-facet="applyFilterChange(() => toggleFacet($event))"
                @apply-date-filter="applyFilterChange()"
                @clear-facets="applyFilterChange(clearAllFilters)"
                @date-range-changed="onDateRangeChanged($event)"
                @sample-date-range-changed="onSampleDateRangeChanged($event)"
                @clear-date-range="applyFilterChange(clearDateRange)"
                @clear-sample-date-range="applyFilterChange(clearSampleDateRange)"
              />
            </v-expansion-panel-text>
          </v-expansion-panel>
        </v-expansion-panels>
      </v-col>

      <!-- Desktop facets sidebar (dataset search only) -->
      <v-col v-if="searchType !== 'author'" cols="12" md="4" class="px-2 d-none d-md-block">
        <SearchFilters
          :facet-options="facetOptions"
          :selected-facets="selectedFacets"
          :selected-date="selectedDate"
          :start-date="startDate"
          :end-date="endDate"
          :start-sample-date="startSampleDate"
          :end-sample-date="endSampleDate"
          :map-visible="mapVisible"
          @toggle-map="mapVisible = !mapVisible"
          @toggle-facet="applyFilterChange(() => toggleFacet($event))"
          @apply-date-filter="applyFilterChange()"
          @clear-facets="applyFilterChange(clearAllFilters)"
          @date-range-changed="onDateRangeChanged($event)"
          @sample-date-range-changed="onSampleDateRangeChanged($event)"
          @clear-date-range="applyFilterChange(clearDateRange)"
          @clear-sample-date-range="applyFilterChange(clearSampleDateRange)"
        />
      </v-col>
      <!-- Search Results -->
      <v-col :cols="12" :md="searchType !== 'author' ? 8 : 12" class="px-2">
        <SearchResultsList
          :results="results"
          :loading="loading"
          :query="displayQuery"
          :type="searchType"
          :total="total"
          :page="currentPage"
          :page-size="pageSize"
          :sort-field="sortField"
          :sort-asc="sortAsc"
          :domain-options="authorFacetOptions.domain || []"
          :institution-options="authorFacetOptions.institution || []"
          @update:page="handlePageChanged"
          @update:sortField="field => handleSortChanged({ sortField: field, sortAsc, page: this.currentPage })"
          @update:sortAsc="asc => handleSortChanged({ sortField, sortAsc: asc, page: this.currentPage })"
          @update:domain="handleDomainFilterChanged"
          @update:institution="handleInstitutionFilterChanged"
        />
      </v-col>
    </v-row>
  </v-container>
</template>

<script>
import dayjs from 'dayjs'
import api from '@/client/api'
import SearchResultsList from '@/components/SearchResultsList.vue'
import SearchFilters from '@/components/SearchFilters.vue'
import { rules } from '@/utils/final'
import { useSnackbarStore } from '@/stores/snackbar'
import L from 'leaflet'
import { addOpenFreeMapLayer } from '@/utils/baseLayer'
import 'leaflet/dist/leaflet.css'
import 'leaflet.markercluster'
import 'leaflet.markercluster/dist/MarkerCluster.css'
import 'leaflet.markercluster/dist/MarkerCluster.Default.css'
import DOMPurify from 'dompurify'
import { addSearchHistoryEntry, getSearchHistoryEntryById } from '@/utils/searchHistory'

export default {
  name: 'SearchResults',
  components: { SearchResultsList, SearchFilters },
  props: {
    // passed by router for category routes
    category: {
      type: String,
      default: null
    }
  },
  data() {
    return {
      results: [],
      loading: true,
      searchQuery: '',
      autocompleteSearch: '',
      autocompleteItems: [],
      autocompleteLoading: false,
      autocompleteTimeout: null,
      selectedFacets: {},
      selectedDate: null,
      selectedStartDate: null,
      selectedEndDate: null,
      selectedStartSampleDate: null,
      selectedEndSampleDate: null,
      facetOptions: {},
      startDate: null,
      endDate: null,
      startSampleDate: null,
      endSampleDate: null,
      queryText: '',
      metadataKeys: [],
      activeSearchType: this.$route.query.type || 'dataset',
      resetQueryBaseOnNextSearch: false,
      isMapSearch: false,
      mapSearchBounds: null,
      lastAppliedHistoryId: null,
      sameSearch: false,
      total: 0,
      currentPage: 1,
      pageSize: 30,
      sortField: 'relevance',
      sortAsc: true,
      authorDomainFilter: null,
      authorInstitutionFilter: null,
      authorFacetOptions: {}, // { domain: [...], institution: [...] }
      rules,
      showSearchInfoDialog: false,
      authorsSearch: this.$route.query.type || 'dataset',
      searchError: '',
      // Result map state
      resultMap: null,
      drawingMode: false,
      mapVisible: false,
      _resultDrawRect: null,
      _resultGeoLayer: null,
      _resultMarkersLayer: null,
      mapPoints: [],
      mapPointsKey: null,
      mapPointsRequestId: 0,
      _resultDrawStartLatLng: null,
      _resultPointerDown: null,
      _resultPointerMove: null,
      _resultPointerUp: null,
    }
  },

  computed: {
    searchType() {
      return this.$route.query.type || 'dataset'
    },
    displayQuery() {
      if (this.isMapSearch) {
        if (this.$route.query.geoText) {
          return `location search: ${this.$route.query.geoText}`
        }
        return `location search: ${this.$route.query.minLat}, ${this.$route.query.maxLat}, ${this.$route.query.minLng}, ${this.$route.query.maxLng}`
      }
      if (this.$route.params.category) {
        return `category: ${this.$route.params.category}`
      }
      if (this.$route.query.type === 'author') {
        return 'author search: ' + (this.$route.query.q || '')
      }
      return 'dataset search: ' + (this.$route.query.q || '')
    }
  },

  watch: {
    '$route.fullPath'(to, from) {
      const wasMapSearch = new URLSearchParams(from?.split('?')[1] || '').get('mapSearch') === 'true'
      const isNowMapSearch = this.$route.query.mapSearch === 'true'
      // Preserve filters when the user clears a map search and stays in dataset mode
      const preserveFilters = wasMapSearch && !isNowMapSearch

      this.isMapSearch = isNowMapSearch
      if (this.isMapSearch) {
        const { minLat, maxLat, minLng, maxLng } = this.$route.query
        if (minLat != null && maxLat != null && minLng != null && maxLng != null) {
          this.mapSearchBounds = { minLat, maxLat, minLng, maxLng }
        } else {
          this.mapSearchBounds = null
        }
      } else {
        this.mapSearchBounds = null
      }
      const routeQuery = this.$route.query.q || ''
      this.searchQuery = routeQuery
      this.autocompleteSearch = routeQuery
      this.activeSearchType = this.$route.query.type || 'dataset'
      this.performSearch(preserveFilters)
    },
    autocompleteSearch(newValue) {
      this.onAutocompleteSearch(newValue)
    },
    // Keep tab selection in sync when route type changes after submit.
    searchType(newType) {
      this.authorsSearch = newType || 'dataset'
    },
    authorsSearch(newType) {
      this.handleSearchTypeChanged(newType)
    },
    mapSearchBounds(newBounds) {
      if (newBounds) this.mapVisible = true
      this.$nextTick(() => this.initResultMap())
    },
    mapVisible(visible) {
      if (visible) {
        this.fetchMapPoints()
        this.$nextTick(() => {
          if (!this.resultMap) {
            this.initResultMap()
          } else {
            this.resultMap.invalidateSize()
          }
        })
      }
    },
    mapPoints() {
      // Map points come from a dedicated request covering the whole result set.
      if (this.mapVisible && this.resultMap) {
        this.renderResultMarkers()
      }
    },
  },

  mounted() {
    const routeQuery = this.$route.query.q || ''
    this.searchQuery = routeQuery
    this.autocompleteSearch = routeQuery
    this.performSearch()
    if (this.mapSearchBounds) {
      this.mapVisible = true
      this.$nextTick(() => this.initResultMap())
    }
  },

  beforeUnmount() {
    this.destroyResultMap()
    if (this.autocompleteTimeout) {
      clearTimeout(this.autocompleteTimeout)
    }
  },

  methods: {
    parseAPIDateToTimestamp(dateValue) {
      const dateString = String(dateValue || '').trim()
      if (!dateString) return null
      const parsed = dayjs(dateString)
      return parsed.isValid() ? parsed.valueOf() : null
    },

    applyFiltersFromHistoryEntry(historyEntry) {
      const filters = historyEntry?.filters && typeof historyEntry.filters === 'object'
        ? historyEntry.filters
        : null

      this.clearAllFilters()
      if (!filters) return

      const facets = filters.facets && typeof filters.facets === 'object' ? filters.facets : {}
      this.selectedFacets = Object.entries(facets).reduce((acc, [key, values]) => {
        if (Array.isArray(values) && values.length > 0) {
          acc[key] = [...values]
        }
        return acc
      }, {})

      const startDateTs = this.parseAPIDateToTimestamp(filters?.dateRange?.startDate)
      const endDateTs = this.parseAPIDateToTimestamp(filters?.dateRange?.endDate)
      if (startDateTs && endDateTs) {
        this.selectedDate = true
        this.selectedStartDate = startDateTs
        this.selectedEndDate = endDateTs
      }

      const startSampleDateTs = this.parseAPIDateToTimestamp(filters?.sampleDateRange?.startSampleDate)
      const endSampleDateTs = this.parseAPIDateToTimestamp(filters?.sampleDateRange?.endSampleDate)
      if (startSampleDateTs && endSampleDateTs) {
        this.selectedStartSampleDate = startSampleDateTs
        this.selectedEndSampleDate = endSampleDateTs
      }
    },

    getCurrentSearchType() {
      if (this.isMapSearch) return 'map'
      if (this.$route.params.category) return 'category'
      return this.searchType || 'dataset'
    },

    getCurrentSearchQuery() {
      if (this.isMapSearch) {
        if (this.$route.query.geoText) {
          return String(this.$route.query.geoText || '').trim()
        }
        const { minLat, maxLat, minLng, maxLng } = this.$route.query
        return [minLat, maxLat, minLng, maxLng].filter((value) => value !== undefined && value !== null && value !== '').join(', ')
      }

      const routeQuery = String(this.$route.query.q || '').trim()
      if (routeQuery) return routeQuery

      if (this.$route.params.category) {
        return String(this.$route.params.category)
      }

      return ''
    },

    hasActiveFilters() {
      const hasFacets = Object.values(this.selectedFacets || {}).some((values) => Array.isArray(values) && values.length > 0)
      const hasDateFilter = Boolean(this.selectedDate)
      const hasSampleDateFilter = Boolean(this.selectedStartSampleDate && this.selectedEndSampleDate)
      return hasFacets || hasDateFilter || hasSampleDateFilter
    },

    recordSearchHistory(numberOfResults) {
      const facetFilters = Object.entries(this.selectedFacets || {}).reduce((acc, [key, values]) => {
        if (Array.isArray(values) && values.length > 0) {
          acc[key] = [...values]
        }
        return acc
      }, {})

      const hasDateFilter = Boolean(this.selectedDate && this.selectedStartDate && this.selectedEndDate)
      const hasSampleDateFilter = Boolean(this.selectedStartSampleDate && this.selectedEndSampleDate)

      addSearchHistoryEntry({
        searchType: this.getCurrentSearchType(),
        dateTime: new Date().toISOString(),
        numberOfResults: Number(numberOfResults) || 0,
        query: this.getCurrentSearchQuery(),
        filtered: this.hasActiveFilters(),
        filters: {
          facets: facetFilters,
          dateRange: hasDateFilter
            ? {
                startDate: this.formatDateForAPI(this.selectedStartDate),
                endDate: this.formatDateForAPI(this.selectedEndDate),
              }
            : null,
          sampleDateRange: hasSampleDateFilter
            ? {
                startSampleDate: this.formatDateForAPI(this.selectedStartSampleDate),
                endSampleDate: this.formatDateForAPI(this.selectedEndSampleDate),
              }
            : null,
        },
      })
    },

    formatDateForAPI(timestamp) {
      if (!timestamp) return null
      const date = new Date(+timestamp)
      return date.toISOString().split('T')[0]
    },

    /**
     * changing page without changing the query (or other filters) should trigger a new fetch of results
     */
    handlePageChanged(page) {
      this.currentPage = page
      this.fetchResults(this.$route.query.q || '', this.$route.params.category)
    },

    /**
     * Changing sort (field or order) : goes back to page 1, as any
     * change that modifies the set/order of the displayed results.
     */
    handleSortChanged({ sortField, sortAsc, page }) {
      this.sortField = sortField
      this.sortAsc = sortAsc
      this.currentPage = page
      this.fetchResults(this.$route.query.q || '', this.$route.params.category)
    },

    /**
     * scientific domain filter (mode author) : back to page 1.
     */
    handleDomainFilterChanged(domain) {
      this.authorDomainFilter = domain
      this.currentPage = 1
      this.fetchResults(this.$route.query.q || '', this.$route.params.category)
    },

    /**
     * institution filter (mode author) : back to page 1.
     */
    handleInstitutionFilterChanged(institution) {
      this.authorInstitutionFilter = institution
      this.currentPage = 1
      this.fetchResults(this.$route.query.q || '', this.$route.params.category)
    },

    handleAuthorResponse(response) {
      if (!response || !response.data) {
        console.error('Invalid response', response)
        this.results = []
        this.total = 0
        this.loading = false
        return
      }

      this.results = response.data.authors || []
      this.total = response.data.total ?? this.results.length
      this.currentPage = response.data.page ?? this.currentPage
      this.pageSize = response.data.pageSize ?? this.pageSize
      this.authorFacetOptions = response.data.facetOptions || {}
      this.recordSearchHistory(this.total)
      this.queryText = response.data.queryText || ''
      this.metadataKeys = []
      this.facetOptions = {}
      this.loading = false
    },

    handleResponse(response) {
      if (!response || !response.data) {
        console.error('Invalid response', response)
        this.results = []
        this.total = 0
        this.loading = false
        return
      }

      this.results = response.data.results || []
      this.total = response.data.total ?? this.results.length
      this.currentPage = response.data.page ?? this.currentPage
      this.pageSize = response.data.pageSize ?? this.pageSize
      this.recordSearchHistory(this.total)
      this.queryText = response.data.queryText || ''
      this.metadataKeys = response.data.metadataKeys || []

      if (this.metadataKeys.length === 0) {
        const keySet = new Set()
        this.results.forEach((result) => {
          Object.keys(result).forEach((key) => {
            if (key !== 'id' && key !== 'title' && key !== 'content' && key !== 'score' && key !== 'metadata') {
              keySet.add(key)
            }
          })
        })
        this.metadataKeys = Array.from(keySet).sort()
      }

      this.facetOptions = response.data.facetOptions || {}

      if (this.isMapSearch) {
        this.mapSearchBounds = this.normalizeMapSearchArea(response.data.geoQuery) || this.mapSearchBounds
      }

      if (
        response.data.dateRange &&
        response.data.dateRange.firstDate &&
        response.data.dateRange.lastDate
      ) {
        this.startDate = dayjs(response.data.dateRange.firstDate).valueOf()
        this.endDate = dayjs(response.data.dateRange.lastDate).valueOf()
      }

      if (
        response.data.sampleDateRange &&
        response.data.sampleDateRange.firstDate &&
        response.data.sampleDateRange.lastDate
      ) {
        this.startSampleDate = dayjs(response.data.sampleDateRange.firstDate).valueOf()
        this.endSampleDate = dayjs(response.data.sampleDateRange.lastDate).valueOf()
      } else {
        this.startSampleDate = null
        this.endSampleDate = null
      }

      this.loading = false
    },

    buildQueryParams(query) {
      const params = { q: query }

      Object.entries(this.selectedFacets).forEach(([key, values]) => {
        if (values && values.length > 0) {
          params[`facets[${key}]`] = values.join(',')
        }
      })

      if (this.selectedDate) {
        params.startDate = this.formatDateForAPI(this.selectedStartDate)
        params.endDate = this.formatDateForAPI(this.selectedEndDate)
      }

      if (this.selectedStartSampleDate && this.selectedEndSampleDate) {
        params.startSampleDate = this.formatDateForAPI(this.selectedStartSampleDate)
        params.endSampleDate = this.formatDateForAPI(this.selectedEndSampleDate)
      }

      // Pagination et tri : communs à toutes les recherches (dataset, category, map)
      params.page = this.currentPage
      params.pageSize = this.pageSize
      params.sortField = this.sortField
      params.sortAsc = this.sortAsc

      return params
    },

    buildAuthorQueryParams(query) {
      const params = {
        name: query,
        page: this.currentPage,
        pageSize: this.pageSize,
        sortField: this.sortField,
        sortAsc: this.sortAsc,
      }
      if (this.authorDomainFilter) {
        params.domain = this.authorDomainFilter
      }
      if (this.authorInstitutionFilter) {
        params.institution = this.authorInstitutionFilter
      }
      return params
    },

    fetchResults(query, category = null) {
      if (this.isMapSearch) {
        this.loading = true
        const textQuery = this.$route.query.q || query || ''
        const params = {
          ...this.buildQueryParams(textQuery),
        }

        if (this.$route.query.geoText) {
          params.geoText = this.$route.query.geoText
        } else {
          params.minLat = this.$route.query.minLat
          params.maxLat = this.$route.query.maxLat
          params.minLng = this.$route.query.minLng
          params.maxLng = this.$route.query.maxLng
        }
        if (!params.q) delete params.q
        this.fetchMapPoints()
        api
          .get('/api/data/mapSearch', { params })
          .then((response) => {
            this.handleResponse(response)
          })
          .catch((error) => {
            console.error('Error fetching map search results:', error)
            this.results = []
            this.total = 0
            this.recordSearchHistory(0)
            this.loading = false
          })
        return
      }

      if (category) {
        this.loading = true
        const params = this.buildQueryParams(query)

        this.fetchMapPoints()
        api
          .get(`/api/category-search/${category}`, { params })
          .then((response) => {
            this.handleResponse(response)
          })
          .catch((error) => {
            console.error('Error fetching category results:', error)
            this.results = []
            this.total = 0
            this.recordSearchHistory(0)
            this.loading = false
          })
        return
      }

      if (!query) {
        this.results = []
        this.total = 0
        this.loading = false
        return
      }

      this.loading = true

      if (this.searchType === 'author') {
        const params = this.buildAuthorQueryParams(query)
        api
          .get('/api/authors/searchByName', { params })
          .then((response) => {
            this.handleAuthorResponse(response)
          })
          .catch((error) => {
            console.error('Error fetching search results:', error)
            this.results = []
            this.total = 0
            this.recordSearchHistory(0)
            this.loading = false
          })
      }
      else {
        const params = this.buildQueryParams(query)
        this.fetchMapPoints()
        api
          .get('/api/semantic-search', { params })
          .then((response) => {
            this.handleResponse(response)
          })
          .catch((error) => {
            console.error('Error fetching search results:', error)
            this.results = []
            this.total = 0
            this.recordSearchHistory(0)
            this.loading = false
          })
      }
    },

    navigateToSearch(payload = {}) {
      const query = String(payload.query || this.autocompleteSearch || this.searchQuery || '').trim()
      if (query) {
        const selectedType = payload.type || this.activeSearchType || this.searchType || 'dataset'
        const routeQuery = { q: query }
        const currentRouteType = this.$route.query.type || 'dataset'
        const canChainFromPreviousQuery = !this.resetQueryBaseOnNextSearch && selectedType === currentRouteType

        // If chaining is allowed and box is unchecked, chain old and new queries
        const previousQuery = String(this.$route.query.q || '').trim()
        const nextQuery = String(query).trim()
        if (canChainFromPreviousQuery && previousQuery && nextQuery && previousQuery !== nextQuery) {
          if (this.sameSearch) {
            routeQuery.q = `${previousQuery} AND ${nextQuery}`
          } else {
            routeQuery.q = nextQuery
          }
        }

        if (selectedType === 'author') {
          routeQuery.type = 'author'
        }

        // Preserve map bounds when submitting a new text search on a map results page
        if (this.isMapSearch) {
          routeQuery.mapSearch = 'true'
          if (this.$route.query.geoText) {
            routeQuery.geoText = this.$route.query.geoText
          } else {
            routeQuery.minLat = this.$route.query.minLat
            routeQuery.maxLat = this.$route.query.maxLat
            routeQuery.minLng = this.$route.query.minLng
            routeQuery.maxLng = this.$route.query.maxLng
          }
        }

        this.$router.push({
          name: 'SearchResults',
          query: routeQuery,
        })
        this.resetQueryBaseOnNextSearch = false
      }
    },

    toggleFacet({ key, value }) {
      if (!this.selectedFacets[key]) {
        this.selectedFacets[key] = []
      }

      const index = this.selectedFacets[key].indexOf(value)
      if (index > -1) {
        this.selectedFacets[key].splice(index, 1)
      } else {
        this.selectedFacets[key].push(value)
      }
    },

    onDateRangeChanged(dateRange) {
      this.selectedStartDate = dateRange.start
      this.selectedEndDate = dateRange.end
      this.selectedDate = true
    },

    onSampleDateRangeChanged(dateRange) {
      this.selectedStartSampleDate = dateRange.start
      this.selectedEndSampleDate = dateRange.end
    },

    clearAllFilters() {
      this.selectedFacets = {}
      this.selectedDate = null
      this.selectedStartDate = null
      this.selectedEndDate = null
      this.selectedStartSampleDate = null
      this.selectedEndSampleDate = null
    },

    clearDateRange() {
      this.selectedDate = null
      this.selectedStartDate = null
      this.selectedEndDate = null
    },

    clearSampleDateRange() {
      this.selectedStartSampleDate = null
      this.selectedEndSampleDate = null
    },

    onAutocompleteSearch(query) {
      const requestId = (this._autocompleteRequestId = (this._autocompleteRequestId || 0) + 1)
      const normalizedQuery = String(query || '').trim()
      if (this.autocompleteTimeout) {
        clearTimeout(this.autocompleteTimeout)
      }

      if (normalizedQuery.length < 3) {
        this.autocompleteItems = []
        this.autocompleteLoading = false
        return
      }

      this.autocompleteLoading = true

      this.autocompleteTimeout = setTimeout(() => {
        if (this.activeSearchType === 'author') {
          api
            .get('/api/autocompletion/users', {
                params: { q: normalizedQuery, limit: 10 }
            })
            .then((response) => {
              if (requestId !== this._autocompleteRequestId) return
              const source = Array.isArray(response.data)
                ? response.data
                : response.data?.suggestions || response.data?.users || response.data?.results || []
              const users = Array.isArray(source) ? source : []

              this.autocompleteItems = users
                .map((user) => {
                  const firstname = String(user?.firstname || user?.firstName || user?.given_name || '').trim()
                  const lastname = String(user?.lastname || user?.lastName || user?.family_name || user?.name || '').trim()
                  const orcid = (user?.orcid && user?.orcid !== 'null') ? user?.orcid : '' 
                  return [firstname, lastname].filter(Boolean).join(' ').trim() + ' (' + user?.email + ') ' + orcid
                })
                .filter(Boolean)

              this.autocompleteLoading = false
            })
            .catch(() => {
              if (requestId !== this._autocompleteRequestId) return
              this.autocompleteItems = []
              this.autocompleteLoading = false
            })
          return
        }

        api
          .get('/api/autocompletion', {
            params: { q: normalizedQuery, limit: 10 }
          })
          .then((response) => {
            if (requestId !== this._autocompleteRequestId) return
            this.autocompleteItems = response.data.suggestions || []
            this.autocompleteLoading = false
          })
          .catch(() => {
            if (requestId !== this._autocompleteRequestId) return
            this.autocompleteItems = []
            this.autocompleteLoading = false
          })
      }, 300)
    },

    handleSearchTypeChanged(type) {
      const nextType = type || 'dataset'
      const currentType = this.$route.query.type || 'dataset'
      const isCurrentlyMapSearch = this.$route.query.mapSearch === 'true'
      let currentDraftQuery = String(this.autocompleteSearch || this.searchQuery || this.$route.query.q || '').trim()

      if (isCurrentlyMapSearch && nextType === 'author') {
        // For author searches, keep only the textual part and discard coordinate-like chunks.
        const mapText = String(this.$route.query.geoText || currentDraftQuery || '').trim()
        currentDraftQuery = mapText
          .replace(/\(?\s*-?\d+(?:\.\d+)?\s*,\s*-?\d+(?:\.\d+)?(?:\s*,\s*-?\d+(?:\.\d+)?\s*,\s*-?\d+(?:\.\d+)?)?\s*\)?/g, ' ')
          .replace(/\s+/g, ' ')
          .trim()
      }

      this.activeSearchType = nextType
      this.resetQueryBaseOnNextSearch = nextType !== currentType
      this.searchQuery = currentDraftQuery
      this.autocompleteSearch = currentDraftQuery
      this.autocompleteItems = []

      if (nextType !== currentType || isCurrentlyMapSearch) {
        const routeQuery = { ...this.$route.query }

        // Leaving map mode for dataset/author tab switches.
        if (nextType === 'dataset' || nextType === 'author') {
          delete routeQuery.mapSearch
          delete routeQuery.geoText
          delete routeQuery.minLat
          delete routeQuery.maxLat
          delete routeQuery.minLng
          delete routeQuery.maxLng
        }

        if (currentDraftQuery) {
          routeQuery.q = currentDraftQuery
        } else {
          delete routeQuery.q
        }
        delete routeQuery.historyId

        if (nextType === 'author') {
          routeQuery.type = 'author'
        }
        else {
          delete routeQuery.type
        }

        this.$router.replace({
          name: 'SearchResults',
          params: this.$route.params,
          query: routeQuery,
        })
      }
    },

    performSearch(preserveFilters = false) {
      const historyId = String(this.$route.query.historyId || '').trim()
      if (historyId) {
        if (historyId !== this.lastAppliedHistoryId) {
          const historyEntry = getSearchHistoryEntryById(historyId)
          this.applyFiltersFromHistoryEntry(historyEntry)
          this.lastAppliedHistoryId = historyId
        }
      } else {
        this.lastAppliedHistoryId = null
        if (!preserveFilters) {
          this.clearAllFilters()
        }
      }

      // Nouvelle recherche : on repart de la page 1 avec le tri par défaut.
      this.currentPage = 1
      this.sortField = 'relevance'
      this.sortAsc = true
      this.authorDomainFilter = null
      this.authorInstitutionFilter = null
      this.authorFacetOptions = {}

      this.isMapSearch = this.$route.query.mapSearch === 'true'

      if (this.isMapSearch) {
        const { minLat, maxLat, minLng, maxLng } = this.$route.query
        if (minLat != null && maxLat != null && minLng != null && maxLng != null) {
          this.mapSearchBounds = { minLat, maxLat, minLng, maxLng }
        } else {
          this.mapSearchBounds = null
        }
        this.fetchResults(null, null)
      } else {
        const category = this.$route.params.category
        const query = this.$route.query.q || ''
        this.fetchResults(query, category)
      }
    },

    normalizeMapSearchArea(geoQuery) {
      if (!geoQuery || typeof geoQuery !== 'object') {
        return null
      }

      const minLat = geoQuery.minLat ?? geoQuery.minlat ?? null
      const maxLat = geoQuery.maxLat ?? geoQuery.maxlat ?? null
      const minLng = geoQuery.minLng ?? geoQuery.minlng ?? null
      const maxLng = geoQuery.maxLng ?? geoQuery.maxlng ?? null
      const geometry = geoQuery.geometry || null

      if (geometry || (minLat != null && maxLat != null && minLng != null && maxLng != null)) {
        return {
          minLat,
          maxLat,
          minLng,
          maxLng,
          geometry,
        }
      }

      return null
    },

    applyFilterChange(mutate) {
      if (mutate) mutate()
      this.currentPage = 1
      this.fetchResults(this.$route.query.q || '', this.$route.params.category)
    },

    handleNewMapSearch({ minLat, maxLat, minLng, maxLng }) {
      this.$router.push({
        name: 'SearchResults',
        query: {
          mapSearch: 'true',
          minLat,
          maxLat,
          minLng,
          maxLng,
          ...(this.$route.query.q ? { q: this.$route.query.q } : {}),
        }
      })
    },

    handleClearMapSearch() {
      const routeQuery = {}
      // Preserve current text query
      if (this.$route.query.q) {
        routeQuery.q = this.$route.query.q
      }
      // Preserve active facets and date filters via selectedFacets/date state —
      // the route watcher will call performSearch which calls fetchResults,
      // and fetchResults calls buildQueryParams which reads this.selectedFacets etc.
      // We navigate without mapSearch params so performSearch runs a semantic search.
      this.$router.push({ name: 'SearchResults', query: routeQuery })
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

    removeDecimalPoints (geoQuery) {
      const pointsSection = geoQuery.split(':')[1]

      if (!pointsSection) {
        return geoQuery
      }

      const formattedPoints = pointsSection
        .replace(/[()]/g, '')
        .split(',')
        .map(point => point.trim())
        .map((point) => {
          const [integerPart, decimalPart] = point.split('.')

          if (decimalPart === undefined) {
            return integerPart
          }

          return `${integerPart}.${decimalPart.charAt(0)}`
        })
      return `location search: (${formattedPoints.join(', ')})`

    },

    clearResultAreaOverlay() {
      if (this._resultDrawRect) {
        try { this._resultDrawRect.remove() } catch (e) {}
        this._resultDrawRect = null
      }

      if (this._resultGeoLayer) {
        try { this._resultGeoLayer.remove() } catch (e) {}
        this._resultGeoLayer = null
      }
    },

    renderResultArea() {
      this.clearResultAreaOverlay()

      if (!this.resultMap || !this.mapSearchBounds) {
        return
      }

      const geoQuery = this.mapSearchBounds
      const geometry = geoQuery.geometry || geoQuery

      if (geometry && geometry.type && geometry.coordinates) {
        this._resultGeoLayer = L.geoJSON(geometry, {
          style: {
            color: '#1976d2',
            weight: 2,
            fillColor: '#1976d2',
            fillOpacity: 0.1,
          },
        }).addTo(this.resultMap)

        const bounds = this._resultGeoLayer.getBounds()
        if (bounds && bounds.isValid()) {
          this.resultMap.fitBounds(bounds, { padding: [30, 30] })
        }
        return
      }

    },

    // Fetches the lightweight marker data for the whole result set (not only the current page).
    // Pagination and sorting do not change the set, so they are excluded from the cache key.
    fetchMapPoints() {
      if (!this.mapVisible) return

      let url
      let params
      const query = this.$route.query.q || ''
      const category = this.$route.params.category
      if (this.isMapSearch) {
        url = '/api/data/mapSearch'
        params = this.buildQueryParams(query)
        if (this.$route.query.geoText) {
          params.geoText = this.$route.query.geoText
        } else {
          params.minLat = this.$route.query.minLat
          params.maxLat = this.$route.query.maxLat
          params.minLng = this.$route.query.minLng
          params.maxLng = this.$route.query.maxLng
        }
        if (!params.q) delete params.q
      } else if (category) {
        url = `/api/category-search/${category}`
        params = this.buildQueryParams(query)
      } else if (query && this.searchType !== 'author') {
        url = '/api/semantic-search'
        params = this.buildQueryParams(query)
      } else {
        this.mapPoints = []
        this.mapPointsKey = null
        return
      }

      delete params.page
      delete params.pageSize
      delete params.sortField
      delete params.sortAsc
      params.mapPoints = true

      const key = JSON.stringify([url, params])
      if (key === this.mapPointsKey) return
      this.mapPointsKey = key

      const requestId = ++this.mapPointsRequestId
      api
        .get(url, { params })
        .then((response) => {
          if (requestId === this.mapPointsRequestId) {
            this.mapPoints = response.data?.points || []
          }
        })
        .catch((error) => {
          if (requestId === this.mapPointsRequestId) {
            console.error('Error fetching map points:', error)
            this.mapPoints = []
            this.mapPointsKey = null
          }
        })
    },

    renderResultMarkers() {
      if (!this.resultMap) return

      if (this._resultMarkersLayer) {
        try { this._resultMarkersLayer.remove() } catch (e) {}
        this._resultMarkersLayer = null
      }

      const markers = L.markerClusterGroup()

      this.mapPoints.forEach((dataset) => {
        if (dataset.latitude != null && dataset.longitude != null) {
          const marker = L.circleMarker([dataset.latitude, dataset.longitude], {
            radius: 6,
            fillColor: '#e65100',
            color: '#b71c1c',
            weight: 1,
            opacity: 1,
            fillOpacity: 0.8,
          })
          marker.bindPopup(
            this.buildDatasetPopupContent(dataset),
            this.getDatasetPopupOptions()
          )
          markers.addLayer(marker)
        }
      })

      this._resultMarkersLayer = markers
      this.resultMap.addLayer(markers)
    },

    onSearchInput(value) {
      const typedValue = String(value || '')
      const currentQuery = String(this.searchQuery || '')
      if (typedValue === '' && currentQuery) {
        // Ignore transient blur resets emitted by autocomplete.
        this.autocompleteSearch = currentQuery
        this.searchQuery = currentQuery
        return
      }

      this.searchError = ''
      this.autocompleteSearch = typedValue
      this.searchQuery = typedValue
    },

    clearSearchInput() {
      this.searchError = ''
      this.autocompleteSearch = ''
      this.searchQuery = ''
    },

    onDatasetAutocompleteSelect(value) {
      this.searchQuery = value
      const selected = String(value || '').trim()
      if (!selected) return
      this.handleSubmit(selected)
    },

    onAuthorAutocompleteSelect(value) {
      this.searchQuery = value
      const selected = String(value || '').split('(')[0].trim()
      if (!selected) return
      this.searchQuery = selected
      this.handleSubmit(selected)
    },

    handleSubmit(queryOverride = null) {
      const sanitizedOverride = typeof queryOverride === 'string' ? queryOverride : null
      const query = String(sanitizedOverride ?? this.autocompleteSearch ?? this.searchQuery ?? '').trim()
      const valid = this.rules.safeCharactersforSearch()(query)
      if (valid === true) {
        this.searchError = ''
        // also run v-form validation if present
        const form = this.$refs.searchForm
        if (!form || !form.validate || form.validate()) {
          this.navigateToSearch({ type: this.authorsSearch, query })
        }
      } else {
        this.searchError = valid
        const snackbar = useSnackbarStore()
        snackbar.trigger({ message: valid, color: 'error', icon: 'mdi-alert-circle' })
      }
    },

    initResultMap() {
      const container = this.$refs.resultMapContainer
      if (!container) return
      if (this.resultMap) {
        this.destroyResultMap()
      }
      const worldBounds = L.latLngBounds([[-90, -185], [90, 185]])
      this.resultMap = L.map(container, {
        maxBounds: worldBounds,
        maxBoundsViscosity: 0.5,
        worldCopyJump: false,
      }).setView([20, 0], 2)
      addOpenFreeMapLayer(this.resultMap)
      this.resultMap.setMinZoom(2)

      // Leaflet needs a size invalidation when map container is mounted/toggled by Vue.
      this.$nextTick(() => {
        setTimeout(() => {
          if (this.resultMap) {
            this.resultMap.invalidateSize()
          }
        }, 0)
      })

      this.renderResultMarkers()

      this.renderResultArea()

      if (this.mapSearchBounds && !this._resultGeoLayer) {
        const { minLat, maxLat, minLng, maxLng } = this.mapSearchBounds
        if (minLat != null && maxLat != null && minLng != null && maxLng != null) {
          const bounds = L.latLngBounds(
            [parseFloat(minLat), parseFloat(minLng)],
            [parseFloat(maxLat), parseFloat(maxLng)]
          )
          this._resultDrawRect = L.rectangle(bounds, { color: '#1976d2', weight: 2, fillOpacity: 0.1 }).addTo(this.resultMap)
          this.resultMap.fitBounds(bounds, { padding: [30, 30] })
        }
      }
    },

    destroyResultMap() {
      if (this.resultMap) {
        const container = this.resultMap.getContainer()
        window.removeEventListener('pointermove', this._resultPointerMove)
        window.removeEventListener('pointerup', this._resultPointerUp)
        window.removeEventListener('pointercancel', this._resultPointerUp)
        container.removeEventListener('pointerdown', this._resultPointerDown)
        try { this.resultMap.remove() } catch (e) {}
        this.resultMap = null
        this.clearResultAreaOverlay()
        this._resultMarkersLayer = null
      }
    },

    toggleResultDrawingMode() {
      this.drawingMode = !this.drawingMode
      if (!this.resultMap) return
      const container = this.resultMap.getContainer()

      if (this.drawingMode) {
        this.resultMap.dragging.disable()
        container.style.cursor = 'crosshair'
        container.style.touchAction = 'none'
        this._resultDrawStartLatLng = null
        if (this._resultDrawRect) { this._resultDrawRect.remove(); this._resultDrawRect = null }

        this._resultPointerMove = (evt) => {
          if (!this._resultDrawStartLatLng) return
          if (evt.cancelable) evt.preventDefault()

          const currentLatLng = this.resultMap.mouseEventToLatLng(evt)
          const b = L.latLngBounds(this._resultDrawStartLatLng, currentLatLng)
          if (this._resultDrawRect) {
            this._resultDrawRect.setBounds(b)
          } else {
            this._resultDrawRect = L.rectangle(b, { color: '#1976d2', weight: 2, fillOpacity: 0.1 }).addTo(this.resultMap)
          }
        }

        this._resultPointerUp = (evt) => {
          if (evt.cancelable) evt.preventDefault()

          window.removeEventListener('pointermove', this._resultPointerMove)
          window.removeEventListener('pointerup', this._resultPointerUp)
          window.removeEventListener('pointercancel', this._resultPointerUp)
          container.removeEventListener('pointerdown', this._resultPointerDown)

          this.resultMap.dragging.enable()
          container.style.cursor = ''
          container.style.touchAction = ''
          this.drawingMode = false

          if (this._resultDrawRect) {
            const bounds = this._resultDrawRect.getBounds()
            this.handleNewMapSearch({
              minLat: bounds.getSouthWest().lat,
              maxLat: bounds.getNorthEast().lat,
              minLng: bounds.getSouthWest().lng,
              maxLng: bounds.getNorthEast().lng,
            })
          }
        }

        this._resultPointerDown = (evt) => {
          if (evt.button !== undefined && evt.button !== 0) return
          if (evt.cancelable) evt.preventDefault()
          evt.stopPropagation()

          this._resultDrawStartLatLng = this.resultMap.mouseEventToLatLng(evt)
          if (this._resultDrawRect) { this._resultDrawRect.remove(); this._resultDrawRect = null }

          window.addEventListener('pointermove', this._resultPointerMove, { passive: false })
          window.addEventListener('pointerup', this._resultPointerUp, { passive: false })
          window.addEventListener('pointercancel', this._resultPointerUp, { passive: false })
        }

        container.addEventListener('pointerdown', this._resultPointerDown, { passive: false })
      } else {
        window.removeEventListener('pointermove', this._resultPointerMove)
        window.removeEventListener('pointerup', this._resultPointerUp)
        window.removeEventListener('pointercancel', this._resultPointerUp)
        container.removeEventListener('pointerdown', this._resultPointerDown)
        this.resultMap.dragging.enable()
        container.style.cursor = ''
        container.style.touchAction = ''
      }
    },

    clearResultMapSearch() {
      this.handleClearMapSearch()
    },
  },
}
</script>

<style scoped>
  .mapCard {
    border-color: #b4b4b4;
    width: 100%;
    max-width: 700px;
    margin: 0 auto;
    align-items: stretch;
    display: block;
  }
  .result-map-container {
    height: 400px;
    border-radius: 4px;
    margin: 0 auto;
    width: 100%;
    max-width: 650px;
    background: #f8f9fa;
    box-sizing: border-box;
    overflow: hidden;
  }

.search-field {
  width: 100%;
}

.search-info-icon {
  cursor: pointer;
  flex-shrink: 0;
}

.search-tips-card {
  text-align: left;
  width: min(calc(100vw - 32px), 1000px);
  max-width: 100%;
}

.results-query-text {
  overflow-wrap: anywhere;
  word-break: break-word;
}

.map-actions-wrap {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}

.mobile-filters-panel {
  margin-bottom: 12px;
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

@media (max-width: 600px) {
  .map-actions-wrap :deep(.v-btn) {
    margin-left: 0 !important;
  }
}


</style>
