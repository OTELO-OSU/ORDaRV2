<template>
  <v-card ref="filtersCard" variant="outlined" class="pa-4 filters-card">
    <v-card-title class="d-flex justify-center">
          <v-icon>mdi-filter</v-icon>
          Filters
        </v-card-title>
    <v-card-text>
      <!-- Map toggle -->
      <h3 class="text-subtitle-1 mb-2">Geographical Area</h3>
      <v-btn
        :color="mapVisible ? 'primary' : ''"
        :variant="mapVisible ? 'tonal' : 'outlined'"
        size="small"
        block
        class="mb-4"
        @click="$emit('toggle-map')"
      >
        <v-icon class="mr-1">{{ mapVisible ? 'mdi-map-minus' : 'mdi-map-plus' }}</v-icon>
        {{ mapVisible ? 'Hide map' : 'Show map' }}
      </v-btn>

      <v-divider class="my-4" variant="dotted"></v-divider>

      <!-- Facet Filters (e.g., Category, Author) -->
      <div v-for="[key, values] in Object.entries(facetOptions)" :key="key">
        <template v-if="values && values.length > 0">
          <div class="d-flex align-center mb-2">
            <h3 class="text-subtitle-1 mb-0">{{ prettyFilters(key) }}</h3>
            <v-spacer></v-spacer>
            <v-btn
              v-if="hasMoreFacetItems(values, key)"
              variant="text"
              color="primary"
              @click="toggleFacetExpand(key)"
            >
              <v-icon>{{ isFacetExpanded(key) ? 'mdi-minus' : 'mdi-plus' }}</v-icon>
            </v-btn>
          </div>
          <div class="d-flex flex-wrap ga-2">
            <v-chip
              v-for="item in getVisibleFacetItems(values, key)"
              :key="item.key"
              :variant="(selectedFacets[key] || []).includes(item.value) ? 'flat' : 'outlined'"
              :color="(selectedFacets[key] || []).includes(item.value) ? 'primary' : 'black'"
              @click="$emit('toggle-facet', {key, value: item.value})"
            >
              {{ item.label }} <span v-if="item.count" class="ml-1 text-caption">({{ item.count }})</span>
            </v-chip>
          </div>
          <v-divider class="my-4" variant="dotted"></v-divider>
        </template>
      </div>

      <!-- Date Range Filter -->
      <div class="mb-4">
        <h3 class="text-subtitle-1 mb-2">Creation Date</h3>
        <v-range-slider
          v-if="!useCompactDateRangeControls"
          v-model="range"
          :min="boundsStartDate"
          :max="boundsEndDate"
          :step="dayStep"
          @end="applyDateRange"
          class="align-center date-range-slider"
          hide-details
        ></v-range-slider>
        <div v-if="!useCompactDateRangeControls" class="date-inputs-under-slider mt-2">
          <v-menu
            v-model="startDateMenu"
            :close-on-content-click="false"
            transition="scale-transition"
            offset-y
            min-width="auto"
          >
            <template #activator="{ props }">
              <v-text-field
                v-model="startInput"
                density="compact"
                class="date-edge-input"
                variant="outlined"
                hide-details
                single-line
                placeholder="start date"
                readonly
                v-bind="props"
              ></v-text-field>
            </template>
            <v-date-picker
              v-model="startInput"
              @update:model-value="applyInputRange"
              :max="formatDateForInput(boundsEndDate)"
              :min="formatDateForInput(boundsStartDate)"
              scrollable
            ></v-date-picker>
          </v-menu>
          <v-menu
            v-model="endDateMenu"
            :close-on-content-click="false"
            transition="scale-transition"
            offset-y
            min-width="auto"
          >
            <template #activator="{ props }">
              <v-text-field
                v-model="endInput"
                density="compact"
                class="date-edge-input"
                variant="outlined"
                hide-details
                single-line
                placeholder="end date"
                readonly
                v-bind="props"
              ></v-text-field>
            </template>
            <v-date-picker
              v-model="endInput"
              @update:model-value="applyInputRange"
              :min="formatDateForInput(boundsStartDate)"
              :max="formatDateForInput(boundsEndDate)"
              scrollable
            ></v-date-picker>
          </v-menu>
        </div>
        <div v-else class="date-inputs-compact d-flex">
          <v-menu
            v-model="startDateMenu"
            :close-on-content-click="false"
            transition="scale-transition"
            offset-y
            min-width="auto"
          >
            <template #activator="{ props }">
              <v-text-field
                v-model="startInput"
                density="compact"
                variant="outlined"
                hide-details
                single-line
                placeholder="start date"
                readonly
                v-bind="props"
              ></v-text-field>
            </template>
            <v-date-picker
              v-model="startInput"
              @update:model-value="applyInputRange"
              :max="formatDateForInput(boundsEndDate)"
              :min="formatDateForInput(boundsStartDate)"
              scrollable
            ></v-date-picker>
          </v-menu>
          <v-menu
            v-model="endDateMenu"
            :close-on-content-click="false"
            transition="scale-transition"
            offset-y
            min-width="auto"
          >
            <template #activator="{ props }">
              <v-text-field
                v-model="endInput"
                density="compact"
                variant="outlined"
                hide-details
                single-line
                placeholder="end date"
                readonly
                v-bind="props"
              ></v-text-field>
            </template>
            <v-date-picker
              v-model="endInput"
              @update:model-value="applyInputRange"
              :min="formatDateForInput(boundsStartDate)"
              :max="formatDateForInput(boundsEndDate)"
              scrollable
            ></v-date-picker>
          </v-menu>
        </div>
        <div class="d-flex gap-2 mt-2">
          <v-btn v-if="selectedDate" size="small" @click="clearDateRange" variant="outlined" color="blue-darken-4">
            Clear Date Filter
          </v-btn>
        </div>
      </div>

      <v-divider class="my-4" variant="dotted"></v-divider>
      
      <!-- Sample Date Range Filter (only show if sample dates exist) -->
      <div v-if="startSampleDate !== null && endSampleDate !== null" class="mb-4">
        <h3 class="text-subtitle-1 mb-2">Sample Date</h3>
        <v-range-slider
          v-if="!useCompactDateRangeControls"
          v-model="sampleRange"
          :min="boundsStartSampleDate"
          :max="boundsEndSampleDate"
          :step="dayStep"
          @end="applySampleDateRange"
          class="align-center date-range-slider"
          hide-details
        ></v-range-slider>
        <div v-if="!useCompactDateRangeControls" class="date-inputs-under-slider mt-2">
          <v-menu
            v-model="startSampleDateMenu"
            :close-on-content-click="false"
            transition="scale-transition"
            offset-y
            min-width="auto"
          >
            <template #activator="{ props }">
              <v-text-field
                v-model="startSampleInput"
                density="compact"
                class="date-edge-input"
                variant="outlined"
                hide-details
                single-line
                placeholder="start date"
                readonly
                v-bind="props"
              ></v-text-field>
            </template>
            <v-date-picker
              v-model="startSampleInput"
              @update:model-value="applyInputSampleRange"
              :max="formatDateForInput(boundsEndSampleDate)"
              :min="formatDateForInput(boundsStartSampleDate)"
              scrollable
            ></v-date-picker>
          </v-menu>
          <v-menu
            v-model="endSampleDateMenu"
            :close-on-content-click="false"
            transition="scale-transition"
            offset-y
            min-width="auto"
          >
            <template #activator="{ props }">
              <v-text-field
                v-model="endSampleInput"
                density="compact"
                class="date-edge-input"
                variant="outlined"
                hide-details
                single-line
                placeholder="end date"
                readonly
                v-bind="props"
              ></v-text-field>
            </template>
            <v-date-picker
              v-model="endSampleInput"
              @update:model-value="applyInputSampleRange"
              :min="formatDateForInput(boundsStartSampleDate)"
              :max="formatDateForInput(boundsEndSampleDate)"
              scrollable
            ></v-date-picker>
          </v-menu>
        </div>
        <div v-else class="date-inputs-compact d-flex">
          <v-menu
            v-model="startSampleDateMenu"
            :close-on-content-click="false"
            transition="scale-transition"
            offset-y
            min-width="auto"
          >
            <template #activator="{ props }">
              <v-text-field
                v-model="startSampleInput"
                density="compact"
                variant="outlined"
                hide-details
                single-line
                placeholder="start date"
                readonly
                v-bind="props"
              ></v-text-field>
            </template>
            <v-date-picker
              v-model="startSampleInput"
              @update:model-value="applyInputSampleRange"
              :max="formatDateForInput(boundsEndSampleDate)"
              :min="formatDateForInput(boundsStartSampleDate)"
              scrollable
            ></v-date-picker>
          </v-menu>
          <v-menu
            v-model="endSampleDateMenu"
            :close-on-content-click="false"
            transition="scale-transition"
            offset-y
            min-width="auto"
          >
            <template #activator="{ props }">
              <v-text-field
                v-model="endSampleInput"
                density="compact"
                variant="outlined"
                hide-details
                single-line
                placeholder="end date"
                readonly
                v-bind="props"
              ></v-text-field>
            </template>
            <v-date-picker
              v-model="endSampleInput"
              @update:model-value="applyInputSampleRange"
              :min="formatDateForInput(boundsStartSampleDate)"
              :max="formatDateForInput(boundsEndSampleDate)"
              scrollable
            ></v-date-picker>
          </v-menu>
        </div>
        <div class="d-flex gap-2 mt-2">
          <v-btn v-if="hasSampleDateFilter" size="small" @click="clearSampleDateRange" variant="outlined" color="blue-darken-4">
            Clear Sample Date Filter
          </v-btn>
        </div>
      </div>
  

      <!-- Clear All Filters Button -->
      <v-btn 
        v-if="Object.values(selectedFacets).some(arr => arr && arr.length > 0) || selectedDate || hasSampleDateFilter" 
        variant="text" 
        @click="clearAllFilters" 
        class="mt-4"
      >
        Remove all filters
      </v-btn>
    </v-card-text>
  </v-card>
</template>

<script>
import { rules } from '@/utils/final'
import { useInstitutionStore } from '@/stores/institutionStore'

export default {
  name: "SearchFilters",
  
  props: {
    // Available facet options with their values and counts
    facetOptions: {
      type: Object,
      default: () => ({})
    },
    // Currently selected facet filters
    selectedFacets: {
      type: Object,
      default: () => ({})
    },
    // Flag indicating if date filter is active
    selectedDate: {
      type: Boolean,
      default: false
    },
    // Min date (timestamp) for the slider range
    startDate: {
      type: Number,
      required: true
    },
    // Max date (timestamp) for the slider range
    endDate: {
      type: Number,
      required: true
    },
    // Min sample date (timestamp) for the slider range
    startSampleDate: {
      type: Number,
      default: null
    },
    // Max sample date (timestamp) for the slider range
    endSampleDate: {
      type: Number,
      default: null
    },
    mapVisible: {
      type: Boolean,
      default: false
    }
  },
  
  data() {
    return {
      range: [null, null],           // Current selected date range [start, end] in timestamps
      sampleRange: [null, null],     // Current selected sample date range [start, end] in timestamps
      startInput: '',
      endInput: '',
      startSampleInput: '',
      endSampleInput: '',
      startDateMenu: false,
      endDateMenu: false,
      startSampleDateMenu: false,
      endSampleDateMenu: false,
      expandedFacets: {},
      boundsStartDate: null,
      boundsEndDate: null,
      boundsStartSampleDate: null,
      boundsEndSampleDate: null,
      filterCardWidth: 0,
      resizeObserver: null,
      rules
    };
  },
  
  watch: {
    // Lock the slider bounds to the first non-null value we ever see.
    // Prevents the track from shrinking once the parent narrows startDate/endDate after a filter is applied.
    startDate: {
      handler(val) {
        if (val === null) return; // sample dates may legitimately not exist for this search
        if (this.boundsStartDate === null) {
          this.boundsStartDate = val;
          this.range = [val, this.boundsEndDate ?? this.endDate];
        }
      },
      immediate: true
    },
    endDate: {
      handler(val) { 
        if (val === null) return;
        if (this.boundsEndDate === null) {
          this.boundsEndDate = val;
          this.range = [this.boundsStartDate ?? this.startDate, val];
        }
      },
      immediate: true
    },
    range: {
      handler(newRange) {
        if (Array.isArray(newRange) && newRange.length === 2) {
          this.startInput = this.formatDateForInput(newRange[0]);
          this.endInput = this.formatDateForInput(newRange[1]);
        }
      },
      deep: true,
    },
    startSampleDate: {
      handler(val) {
        if (val === null) return; // sample dates may legitimately not exist for this search
        if (this.boundsStartSampleDate === null) {
          this.boundsStartSampleDate = val;
          this.sampleRange = [val, this.boundsEndSampleDate ?? this.endSampleDate];
        }
      },
      immediate: true
    },
    endSampleDate: {
      handler(val) {
        if (val === null) return;
        if (this.boundsEndSampleDate === null) {
          this.boundsEndSampleDate = val;
          this.sampleRange = [this.boundsStartSampleDate ?? this.startSampleDate, val];
        }
      },
      immediate: true
    },
    sampleRange: {
      handler(newRange) {
        if (Array.isArray(newRange) && newRange.length === 2) {
          this.startSampleInput = this.formatDateForInput(newRange[0]);
          this.endSampleInput = this.formatDateForInput(newRange[1]);
        }
      },
      deep: true,
    },
    facetOptions: {
      handler(newFacetOptions) {
        this.prefetchInstitutionFacetNames(newFacetOptions)
      },
      deep: true,
      immediate: true,
    },
  },
  
  computed: {
    // Format start date for display
    formattedStartDate() {
      return this.toLocaleDateString(this.range[0]);
    },
    // Format end date for display
    formattedEndDate() {
      return this.toLocaleDateString(this.range[1]);
    },
    dayStep() {
      return 24 * 60 * 60 * 1000;
    },
    useCompactDateRangeControls() {
      // Keep slider mode unless the card is truly too narrow for
      // input + slider + input layout.
      return this.filterCardWidth > 0 && this.filterCardWidth < 40;
    },
    // Check if sample date filter is active
     hasSampleDateFilter() {
      if (this.boundsStartSampleDate === null || this.boundsEndSampleDate === null) return false;
      return this.sampleRange[0] !== this.boundsStartSampleDate || this.sampleRange[1] !== this.boundsEndSampleDate;
    },
  },
  
  methods: {
    isInstitutionFacetKey(key) {
      const normalized = String(key || '').toLowerCase()
      return normalized === 'institution' || normalized === 'affiliation' || normalized === 'affiliations'
    },
    normalizeInstitutionId(value) {
      if (value === null || value === undefined || value === '') return null

      if (typeof value === 'number') {
        return Number.isFinite(value) ? value : null
      }

      if (typeof value === 'string') {
        const trimmed = value.trim()
        if (!trimmed || !/^\d+$/.test(trimmed)) return null
        const parsed = Number(trimmed)
        return Number.isFinite(parsed) ? parsed : null
      }

      return null
    },
    extractInstitutionFacetId(item) {
      if (item && typeof item === 'object') {
        const rawValue = 'value' in item ? item.value : item
        if (rawValue && typeof rawValue === 'object') {
          return this.normalizeInstitutionId(rawValue.id ?? rawValue.value ?? rawValue.entityId)
        }
        return this.normalizeInstitutionId(rawValue)
      }

      return this.normalizeInstitutionId(item)
    },
    async fetchInstitutionNameById(id) {
      // Use the institution store for all lookups and fetching
      const store = useInstitutionStore()
      await store.fetchNameById(id, false)
    },
    prefetchInstitutionFacetNames(facetOptions) {
      // Use the institution store to preload all institution names
      const store = useInstitutionStore()
      if (!facetOptions || typeof facetOptions !== 'object') return

      const ids = []
      Object.entries(facetOptions).forEach(([facetKey, values]) => {
        if (!this.isInstitutionFacetKey(facetKey) || !Array.isArray(values)) return
        values.forEach((item) => {
          const institutionId = this.extractInstitutionFacetId(item)
          if (institutionId !== null) {
            ids.push(institutionId)
          }
        })
      })
      if (ids.length > 0) {
        store.preloadNames(ids)
      }
    },
    prettyFilters(key) {
      const mapping = {
        'category': 'Scientific Fields',
        'access_type': 'Access Right',
        'auteurs': 'Authors',
        'institution': 'Affiliations',
        'file_type': 'File Types',
        'sample_type': 'Sample Kind',
        'keywords': 'Keywords',
      }
      return mapping[key.toLowerCase()] || key.charAt(0).toUpperCase() + key.slice(1)
    },
    /**
     * Normalize facet values to consistent format
     * Backend may send strings or objects with {value, count}
     */
    getFacetItems(values, key) {
      const normalizedKey = String(key || '').toLowerCase()
      const items = values
        .map((item, index) => {
          const count = item && typeof item === 'object' && typeof item.count === 'number' ? item.count : null
          const rawValue = item && typeof item === 'object' && 'value' in item ? item.value : item

          if (['auteur', 'auteurs', 'author', 'authors'].includes(normalizedKey)) {
            const author = this.extractAuthor(rawValue)
            if (author) {
              const firstName = author.firstname || ''
              const lastName = author.lastname || ''
              const label = `${firstName} ${lastName}`.trim() || author.orcid || '-'
              const value = author.orcid || label
              return { value, label, count, key: value || `${key}-${index}` }
            }
          }

          if (this.isInstitutionFacetKey(normalizedKey)) {
            const store = useInstitutionStore()
            const institutionId = this.extractInstitutionFacetId(item)

            if (institutionId !== null) {
              const cacheKey = String(institutionId)
              // Trigger fetch if not already loaded
              if (!store.namesById[cacheKey] && !store.pending[cacheKey]) {
                store.fetchNameById(institutionId, false)
              }
              const [resolvedName] = store.getName(institutionId)
              const label = resolvedName && resolvedName.trim() ? resolvedName : cacheKey
              return { value: cacheKey, label, count, key: cacheKey || `${key}-${index}` }
            }

            if (typeof rawValue === 'string' && rawValue.trim()) {
              const label = rawValue.trim()
              return { value: label, label, count, key: label || `${key}-${index}` }
            }
          }

          if (typeof rawValue === 'string') {
            return { value: rawValue, label: rawValue, count, key: rawValue || `${key}-${index}` }
          }

          return null
        })
        .filter(Boolean)

      return items.sort((a, b) => {
        const aCount = typeof a.count === 'number' ? a.count : 0
        const bCount = typeof b.count === 'number' ? b.count : 0
        return bCount - aCount
      })
    },
    getVisibleFacetItems(values, key) {
      const items = this.getFacetItems(values, key)
      if (this.isFacetExpanded(key)) return items
      return items.slice(0, 5).map((item, index) => ({ ...item, label: item.label && item.label.length > 20 ? item.label.slice(0, 20) + '...' : item.label }))
    },
    hasMoreFacetItems(values, key) {
      return this.getFacetItems(values, key).length > 5
    },
    isFacetExpanded(key) {
      return !!this.expandedFacets[key]
    },
    toggleFacetExpand(key) {
      this.expandedFacets = {
        ...this.expandedFacets,
        [key]: !this.expandedFacets[key],
      }
    },
    extractAuthor(value) {
      if (!value) return null

      if (Array.isArray(value)) {
        const first = value.find((entry) => entry && typeof entry === 'object')
        return first ? this.extractAuthor(first) : null
      }

      if (value && typeof value === 'object') {
        if (value.auteur) return this.extractAuthor(value.auteur)
        if (value.author) return this.extractAuthor(value.author)
        if (value.firstname || value.lastname || value.orcid) return value
      }

      return null
    },
    
    /**
     * Format timestamp to YYYY-MM-DD string for input fields
     */
    formatDateForInput(timestamp) {
      if (!timestamp) return '';

      const date = new Date(+timestamp);
      if (Number.isNaN(date.getTime())) return '';

      const year = date.getFullYear();
      const month = String(date.getMonth() + 1).padStart(2, '0');
      const day = String(date.getDate()).padStart(2, '0');
      return `${year}-${month}-${day}`;
    },

    applyDateRange() {
      if (Array.isArray(this.range) && this.range.length === 2) {
        if (this.range[0] === this.boundsStartDate && this.range[1] === this.boundsEndDate) {
          this.$emit('clear-date-range');
          return;
        }
        this.$emit('date-range-changed', { start: this.range[0], end: this.range[1] });
      }
      this.$emit('apply-date-filter');
    },
    clearDateRange() {
      // Reset range to the locked full bounds, not the (possibly narrowed) props
      this.range = [this.boundsStartDate, this.boundsEndDate];
      this.$emit('clear-date-range');
    },
    applySampleDateRange() {
      if (Array.isArray(this.sampleRange) && this.sampleRange.length === 2) {
        if (this.sampleRange[0] === this.boundsStartSampleDate && this.sampleRange[1] === this.boundsEndSampleDate) {
          this.$emit('clear-sample-date-range');
          return;
        }
        this.$emit('sample-date-range-changed', { start: this.sampleRange[0], end: this.sampleRange[1] });
      }
      this.$emit('apply-date-filter');
    },
    clearSampleDateRange() {
      // Reset sample range to the locked full bounds, not the (possibly narrowed) props
      this.sampleRange = [this.boundsStartSampleDate, this.boundsEndSampleDate];
      this.$emit('clear-sample-date-range');
    },
    clearAllFilters() {
      this.range = [this.boundsStartDate, this.boundsEndDate];
      if (this.boundsStartSampleDate !== null && this.boundsEndSampleDate !== null) {
        this.sampleRange = [this.boundsStartSampleDate, this.boundsEndSampleDate];
      }
      this.$emit('clear-facets');
    },
    applyInputRange() {
      if (!Array.isArray(this.range) || this.range.length !== 2) return;

      const parseInput = (value, fallback) => {
        if (!value) return fallback;
        const parsed = Date.parse(value);
        return isNaN(parsed) ? fallback : parsed;
      };

      let start = parseInput(this.startInput, this.range[0]);
      let end = parseInput(this.endInput, this.range[1]);

      start = Math.max(this.boundsStartDate, Math.min(start, this.boundsEndDate));
      end = Math.max(this.boundsStartDate, Math.min(end, this.boundsEndDate));

      if (start > end) {
        [start, end] = [end, start];
      }

      this.range = [start, end];
      this.applyDateRange();
    },
    applyInputSampleRange() {
      if (!Array.isArray(this.sampleRange) || this.sampleRange.length !== 2) return;

      const parseInput = (value, fallback) => {
        if (!value) return fallback;
        const parsed = Date.parse(value);
        return isNaN(parsed) ? fallback : parsed;
      };

      let start = parseInput(this.startSampleInput, this.sampleRange[0]);
      let end = parseInput(this.endSampleInput, this.sampleRange[1]);

      start = Math.max(this.boundsStartSampleDate, Math.min(start, this.boundsEndSampleDate));
      end = Math.max(this.boundsStartSampleDate, Math.min(end, this.boundsEndSampleDate));

      if (start > end) {
        [start, end] = [end, start];
      }

      this.sampleRange = [start, end];
      this.applySampleDateRange();
    },
    updateFilterCardWidth() {
      const cardElement = this.$refs.filtersCard && this.$refs.filtersCard.$el
        ? this.$refs.filtersCard.$el
        : this.$refs.filtersCard

      if (!cardElement || !cardElement.getBoundingClientRect) return

      const nextWidth = Math.round(cardElement.getBoundingClientRect().width)
      if (nextWidth > 0) {
        this.filterCardWidth = nextWidth
      }
    },
    setupFilterResizeObserver() {
      const cardElement = this.$refs.filtersCard && this.$refs.filtersCard.$el
        ? this.$refs.filtersCard.$el
        : this.$refs.filtersCard

      if (!cardElement) return

      this.updateFilterCardWidth()

      if (typeof ResizeObserver === 'undefined') return

      this.resizeObserver = new ResizeObserver(() => {
        this.updateFilterCardWidth()
      })

      this.resizeObserver.observe(cardElement)
    },
  },
  
  mounted() {
    this.$nextTick(() => {
      this.setupFilterResizeObserver()
    })
  },
  beforeUnmount() {
    if (this.resizeObserver) {
      this.resizeObserver.disconnect()
      this.resizeObserver = null
    }
  },
}
</script>

<style scoped>
.sticky-top {
  position: sticky;
  top: 20px;
}

.filters-card {
  width: 100%;
  min-width: 0;
}

.filters-card :deep(.v-card-text) {
  overflow: visible;
}

.date-range-slider {
  min-width: 0;
  width: 100%;
}

.date-range-slider :deep(.v-slider-track) {
  min-width: 0;
}

.date-inputs-under-slider {
  display: flex;
  justify-content: space-between;
  gap: 12px;
  width: 100%;
  min-width: 0;
}

.date-edge-input {
  width: 100%;
  min-width: 0;
  max-width: 120px;
}

.date-inputs-under-slider > * {
  flex: 0 1 calc(50% - 6px);
  min-width: 0;
  max-width: 120px;
}

.date-inputs-compact {
  gap: 8px;
  width: 100%;
  min-width: 0;
}

.date-inputs-compact :deep(.v-input) {
  flex: 1 1 0;
  min-width: 0;
}

.date-inputs-compact > * {
  flex: 1 1 0;
  min-width: 0;
}

@media (max-width: 960px) {
  .sticky-top {
    position: static;
    top: auto;
  }
}

</style>