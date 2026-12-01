<template>
  <div class="search-results">

    <!-- Loading State -->
    <v-row v-if="loading" justify="center">
      <v-col cols="12" class="text-center">
        <v-progress-circular
          indeterminate
          color="primary"
          size="64"
        ></v-progress-circular>
        <p class="mt-4">Loading...</p>
      </v-col>
    </v-row>

    <!-- No Results State -->
    <v-row v-else-if="effectiveFilteredResults.length === 0" justify="center">
      <v-col cols="12" class="text-center">
        <v-alert type="warning" variant="tonal" class="mb-4">
          <v-icon size="large" class="mb-2">mdi-magnify-close</v-icon>
          <div>
            <div class="text-h6">No results found</div>
            <div>Try another search.</div>
          </div>
        </v-alert>
      </v-col>
    </v-row>

    <!-- Sort & Pagination controls -->
    <v-row v-else>
      <v-col cols="12">
        <v-row class="mb-2">
          <v-col cols="12" sm="auto">
            <span class="text-body-2 text-medium-emphasis">
              {{ total }} result{{ total !== 1 ? 's' : '' }}
            </span>
          </v-col>
          <v-spacer />
          <!-- Author-mode inline filters -->
          <template v-if="type === 'author'">
            <v-col cols="12" sm="auto">
              <v-select
                v-model="domainFilterModel"
                :items="authorDomainOptions"
                label="Scientific domain"
                density="compact"
                hide-details
                clearable
                style="min-width: 200px;"
                variant="outlined"
              />
            </v-col>
            <v-col cols="12" sm="auto">
              <v-select
                v-model="institutionFilterModel"
                :items="authorInstitutionOptions"
                label="Institution"
                density="compact"
                hide-details
                clearable
                style="min-width: 200px;"
                variant="outlined"
              />
            </v-col>
          </template>

          <v-col cols="12" sm="auto" class="d-flex align-center gap-2">
            <v-select
              v-model="sortFieldModel"
              :items="currentSortOptions"
              item-title="label"
              item-value="value"
              label="Sort by"
              density="compact"
              hide-details
              style="min-width: 180px;"
              variant="outlined"
            />
            <v-btn
              icon
              variant="text"
              density="compact"
              class="ml-2"
              :title="sortAsc ? 'Ascending' : 'Descending'"
              @click="sortAscModel = !sortAscModel"
            >
              <v-icon>{{ sortAsc ? 'mdi-sort-ascending' : 'mdi-sort-descending' }}</v-icon>
            </v-btn>
          </v-col>
        </v-row>
      </v-col>
    </v-row>

    <!-- Results Table -->

     <!-- Pagination -->
    <v-row v-if="totalPages > 1" justify="center" class="mt-2">
      <v-col cols="12" class="d-flex justify-center">
        <v-pagination
          v-model="currentPage"
          :length="totalPages"
          :total-visible="7"
          rounded="circle"
        />
      </v-col>
    </v-row>
    
    <div v-if="effectiveFilteredResults.length > 0">
      <v-row>      
        <v-col cols="12">

        <!-- Author result cards -->
        <template v-if="type === 'author'">
          <v-card
            v-for="author in effectiveFilteredResults"
            :key="author.id"
            class="mb-4"
            @click="goToAuthorById(author)"
            style="cursor: pointer; border-color: turquoise;"
            variant="outlined"
          >
            <v-card-title class="text-center">
              {{ author.firstname }} {{ author.lastname }}
            </v-card-title>
            <v-divider variant="dotted" color="yellow-darken-3" :thickness="3" class="opacity-100"></v-divider>
            <v-card-text>
              <v-row dense>
                <v-col cols="12" sm="6" v-if="author.institution">
                  <p><strong>Affiliation:</strong> {{ author.institution || 'N/A' }}</p>
                  <p><strong>Affiliation ROR:</strong> {{ author.institutionROR || 'N/A' }}</p>
                </v-col>
                <v-col cols="12" sm="6">
                  <p v-if="author.orcid">
                    <strong>ORCID: </strong>
                    <span style="display:inline-flex; align-items:center; gap:6px;">
                      {{ author.orcid }}
                      <a :href="'https://orcid.org/' + author.orcid" target="_blank" rel="noopener" @click.stop>
                        <v-img :src="Ologo" contain width="18" height="18" />
                      </a>
                    </span>
                  </p>
                  <p v-else><strong>ORCID:</strong> N/A</p>
                </v-col>
                <v-col cols="12" sm="6">
                  <p><strong>Scientific domain(s):</strong> {{ author.scientificDomain || 'N/A' }}</p>
                </v-col>
                <v-col cols="12" sm="6">
                  <p><strong>Datasets:</strong> {{ author.dataset_count ?? 'N/A' }}</p>
                </v-col>
              </v-row>
            </v-card-text>
          </v-card>
        </template>

        <!-- Dataset result cards -->
        <template v-else>
          <v-card v-for="result in effectiveFilteredResults"
          :key="result.id" 
          class="mb-4" 
          @click="goToDetail(result)" 
          style="cursor: pointer; border-color: rgb(var(--v-theme-anchor));" 
          variant="outlined"
          >
          <v-card-title class="position-relative text-center result-card-title">
            <span class="d-block result-title-text">{{ result.title }}</span>
            <span class="text-body-2 result-doi-text">
              {{ result.doi }}
            </span>
          </v-card-title>
          <v-card-subtitle class="result-description-wrap">
            <p class="result-description-text">{{ result.description }}</p>
          </v-card-subtitle>
          <v-divider variant="dotted" gradient color="anchor" :thickness="3" class="opacity-100 mt-4"></v-divider>
          <v-card-text>
            <div class="result-meta-line">
              <p class="result-meta-left"><strong>Scientific Domains:</strong> {{ result.category }}</p>
              <p class="result-meta-right"><strong>Version:</strong> {{ result.version || 'N/A' }}</p>
            </div>
            <p><strong>Affiliation:</strong> {{ result.institution }}</p>
            <div v-if="result.authors && result.authors.length">
              <strong>Author(s):</strong>
              <v-list density="compact" bg-color="transparent">
                <v-list-item v-for="(author, index) in result.authors" :key="index">
                  <template #prepend>
                    <v-icon>mdi-account</v-icon>
                  </template>
                  <v-list-item-title>
                    <a v-if="author.id" href="#" @click.stop.prevent="goToAuthor(author)">{{ author.displayName}}</a>
                    <p v-else>{{ author.displayName }}</p>
                  </v-list-item-title>
                  <v-list-item-subtitle v-if="author.orcid">
                    <span style="display:inline-flex; align-items:center; gap:8px;">
                      <span>{{ author.orcid }}</span>
                      <a :href="'https://orcid.org/' + author.orcid" target="_blank" rel="noopener" @click.stop>
                        <v-img :src="Ologo" contain width="18" height="18" />
                      </a>
                    </span>
                  </v-list-item-subtitle>
                </v-list-item>
              </v-list>
            </div>
            <div v-else>
              <strong>Author(s) :</strong> N/A
              <v-spacer class="my-2"></v-spacer>
            </div>
            <v-row>
              <v-col cols="12" md="4">
                <v-card :color="result.accessType === 'Open' ? 'success' : result.accessType === 'Closed' ? 'error' : 'warning'" variant="tonal" height="100%" class="d-flex align-center">
                  <v-card-text class="d-flex justify-center">
                    <p> {{ result.accessType || 'N/A' }}</p>
                  </v-card-text>
                </v-card>
              </v-col>
              <v-col cols="12" md="4">
                <v-card variant="outlined">
                  <v-card-text>
                    <strong>Creation date: </strong> <p>{{ result.date || 'N/A' }}</p>
                  </v-card-text>
                </v-card>
              </v-col>
              <v-col cols="12" md="4">
                <v-card v-if="result.sampleDates.length || result.samplePeriods.length" variant="outlined">
                  <v-card-text>
                    <strong>Sampling date: </strong>
                    <p v-if="result.sampleDates.length >1 ">{{ result.sampleDates[0] }} - {{ result.sampleDates[result.sampleDates.length - 1] }}</p>
                    <p v-else-if="result.sampleDates.length">{{ result.sampleDates[0] }}</p>
                    <p v-else-if="result.samplePeriods.length >1">{{ result.samplePeriods[0] }} - {{ result.samplePeriods[result.samplePeriods.length - 1] }}</p>
                    <p v-else-if="result.samplePeriods.length">{{ result.samplePeriods[0] }}</p>
                  </v-card-text>
                </v-card>
              </v-col>
            </v-row>
          </v-card-text>
        </v-card>
        </template>

        </v-col>
      </v-row>
    </div>

    <!-- Pagination -->
    <v-row v-if="totalPages > 1" justify="center" class="mt-2">
      <v-col cols="12" class="d-flex justify-center">
        <v-pagination
          v-model="currentPage"
          :length="totalPages"
          :total-visible="7"
          rounded="circle"
        />
      </v-col>
    </v-row>
  </div>
</template>

<script>
import Ologo from "@/assets/orcid-logo.png"
import { useInstitutionStore } from '@/stores/institutionStore'

export default {
  name: "SearchResultsList",
  
  props: {
    results: {type: Array,default: () => []},  // Search results from API
    loading: {type: Boolean,default: false},   // Loading state
    query: {type: String,default: ''},         // Search query text for display
    type: {type: String,default: 'dataset'},   // Search type: 'dataset' (default) or 'author'
    total: { type: Number, default: 0 },       // real total number of results, for pagination
    page: { type: Number, default: 1 },        // current page number, controlled by parent
    pageSize: { type: Number, default: 30 },
    sortField: { type: String, default: 'relevance' },  // controlled by parent, sorting is done server-side
    sortAsc: { type: Boolean, default: true },
    domainOptions: { type: Array, default: () => [] },
    institutionOptions: { type: Array, default: () => [] },
  },

  emits: ['update:page', 'update:sortField', 'update:sortAsc', 'update:domain', 'update:institution'],
  
  data() {
    return {
      Ologo,
      authorFilterDomain: null,
      authorFilterInstitution: null,
    }
  },

  computed: {
    currentSortOptions() {
      if (this.type === 'author') {
        return [
          { label: 'Last name', value: 'lastname' },
          { label: 'First name', value: 'firstname' },
          { label: 'Relevance', value: 'relevance'}
        ];
      }
      return [
        { label: 'Title', value: 'title' },
        { label: 'Creation date', value: 'date' },
        { label: 'Sampling date', value: 'sampleDate' },
        { label: 'Relevance', value: 'relevance'}
      ];
    },

    sortFieldModel: {
      get() { return this.sortField; },
      set(value) { this.$emit('update:sortField', value); },
    },
    sortAscModel: {
      get() { return this.sortAsc; },
      set(value) { this.$emit('update:sortAsc', value); },
    },
    domainFilterModel: {
      get() { return this.authorFilterDomain; },
      set(value) {
        this.authorFilterDomain = value ?? null;
        this.$emit('update:domain', this.authorFilterDomain);
      },
    },
    institutionFilterModel: {
      get() { return this.authorFilterInstitution; },
      set(value) {
        this.authorFilterInstitution = value ?? null;
        this.$emit('update:institution', this.authorFilterInstitution);
      },
    },

    // bridge between parent-controlled page prop and local state
    currentPage: {
      get() {
        return this.page;
      },
      set(value) {
        this.$emit('update:page', value);
      },
    },

    totalPages() {
      return Math.ceil(this.total / this.pageSize) || 1;
    },

    /** Flattened author results */
    authorFlattenedResults() {
      
      return this.results.map(item => {
        const firstname = item.firstname || '';
        const lastname = item.name || '';
        const domains = item.scientific_field || '';
        return {
          id: item.id || null,
          email: item.email || null,
          firstname,
          lastname,
          institution: this.formatInstitution(item.institution),
          institutionROR: item.institutionROR || null,
          orcid: item.orcid || null,
          dataset_count: item.dataset_count ?? null,
          scientificDomain: Array.isArray(domains) ? domains.join(', ') : (domains || null),
        };
      });
    },

    authorDomainOptions() {
      return this.toSelectItems(this.domainOptions);
    },

    authorInstitutionOptions() {
      return this.toSelectItems(this.institutionOptions).map(item =>
        item.value === '-' ? { ...item, title: item.title.replace('-', 'Not specified') } : item
      );
    },

    /** Filtering, sorting and pagination are all done server-side */
    effectiveFilteredResults() {
      return this.type === 'author' ? this.authorFlattenedResults : this.flattenedResults;
    },

    /**
     * Flatten dataset results for table display
     */
    flattenedResults() {
      return this.results.map(item => {
        const rawAuthors = this.extractRawAuthors(item)
        const normalizedAuthors = this.normalizeAuthors(rawAuthors)
        return {
          id: item.id || '',
          category: this.formatCategory(item.category),
          version: item.version || '-',
          authors: normalizedAuthors,
          auteurs: this.formatAuthors(rawAuthors),
          orcid: Array.isArray(rawAuthors) ? rawAuthors.map(a => a.orcid).filter(Boolean).join(', ') : '-',
          title: item.title || '-',
          description: item.description || '-',
          date: this.formatDate(item.date),
          doi: item.doi || '',
          institution:  this.formatInstitution(item.institution) || '-',
          sampleDates: this.formatSampleDates(item.sampleDate),
          samplePeriods: this.formatSamplePeriods(item.samplePeriods),
          accessType: item.accessType || item.access_type || '',
        };
      });
    }
  },
  
  methods: {
    extractRawAuthors(item) {
      const direct = item.auteurs
      if (direct) return direct

      const metadata = item.metadata || {}
      return metadata.auteur ?? null
    },

    normalizeAuthors(rawAuthors) {
      if (!rawAuthors) return []

      const source = Array.isArray(rawAuthors)
        ? rawAuthors
        : typeof rawAuthors === 'object'
          ? Object.values(rawAuthors)
          : []

      return source
        .filter(author => author && typeof author === 'object')
        .map(author => {
          const displayName = `${author.firstname || ''} ${author.lastname || author.name || ''}`.trim() || author.email || 'Unknown author'
          return {
            id: author.id || null,
            firstname: author.firstname,
            lastname: author.lastname || author.name,
            email: author.email || null,
            displayName,
            orcid: author.orcid || null,
            dataset_count: author.dataset_count ?? null,
            institution: this.formatInstitution(author.institution) || null,
            institutionROR: author.institutionROR|| null,
          }
        })
    },

    formatCategory(category) {
      if (!category) return '-'
      if (Array.isArray(category)) {
        const validCategories = category
          .map(cat => (typeof cat === 'string' ? cat.trim() : ''))
          .filter(Boolean)
        return validCategories.length > 0 ? validCategories.join(', ') : '-'
      }
      if (typeof category === 'string') return category.trim() || '-'
      return '-'
    },
    formatAuthors(rawAuthors) {
      if (!rawAuthors) return '-'

      if (Array.isArray(rawAuthors)) {
        const formatted = rawAuthors
          .map((author) => {
            if (!author || typeof author !== 'object') return null
            const firstName = author.firstname || ''
            const lastName = author.lastname || ''
            const baseName = `${firstName} ${lastName}`.trim()
            return baseName ? baseName : null
          })
          .filter(Boolean)

        return formatted.length > 0 ? formatted.join(', ') : '-'
      }

      if (typeof rawAuthors === 'string') return rawAuthors || '-'

      return '-'
    },

    formatInstitution(institution) {
      if (!institution) return '-'
      // Use the institution store for all lookups and fetching
      const store = useInstitutionStore()
      if (Array.isArray(institution)) {
        const nonNullInstitutions = institution.filter(inst => inst != null)
        if (nonNullInstitutions.length === 0) return '-'
        let institutions = [...new Map(nonNullInstitutions.map(item => [item.ror, item])).values()]; 
        return institutions.map(inst => store.getName(inst, false)[0]).join(', ')
      }
      else if (typeof institution === 'string') {
        const name = store.getName(institution,false)[0]
        return name || '-'
      }
    },

    formatDate(value) {
      if (!value) return null
      const timestamp = this.getTimestamp(value)
      if (!timestamp) return null
      return new Date(timestamp).toLocaleDateString()
    },

    getTimestamp(value) {
      if (!value) return 0
      const parsed = new Date(value)
      return Number.isNaN(parsed.getTime()) ? 0 : parsed.getTime()
    },

    toSelectItems(options) {
      return (options || []).map(o => {
        const value = typeof o === 'object' ? o.value : o;
        const title = typeof o === 'object' && o.count != null ? `${value} (${o.count})` : String(value);
        return { title, value };
      });
    },

    formatSampleDates(value) {
      if (!value) return [];
      const list = Array.isArray(value) ? value : [value];
      // Keep only the first and last date if there are multiple dates, and format them
      if (list.length >= 2) {
        const sortedDates = list
          .map(d => this.getTimestamp(d))
          .filter(ts => ts > 0)
          .sort((a, b) => a - b);
        return [this.formatDate(sortedDates[0]), this.formatDate(sortedDates[sortedDates.length - 1])];
      }
      return list.map(d => this.formatDate(d)).filter(Boolean);
    },

    formatSamplePeriods(periods) {
      if (!Array.isArray(periods)) return [];
      // Keep only the first date of the first period and the last date of the last period, and format them
      if (periods.length >= 2) {
        const sortedPeriods = periods
          .map(p => ({
            start: this.getTimestamp(p?.start),
            end: this.getTimestamp(p?.end)
          }))
          .filter(p => p.start > 0 || p.end > 0)
          .sort((a, b) => (a.start || 0) - (b.start || 0));
        return [
          this.formatDate(sortedPeriods[0].start),
          this.formatDate(sortedPeriods[sortedPeriods.length - 1].end)
        ].filter(Boolean);
      }
      return periods
        .map(p => {
          const start = this.formatDate(p?.start);
          const end = this.formatDate(p?.end);
          if (start && end) return `${start} - ${end}`;
          return start || end || null;
        })
        .filter(Boolean);
    },

    /**
     * Navigate to dataset detail page
     */
    goToDetail(item) {
      if (!item || !item.doi) return
      this.$router.push({ path: `/data/show/${item.doi}` });
    },

    async goToAuthor(author) {
      if (!author) return

      try {
        if (author.id) {
          this.$router.push({ name: 'AuthorPage', params: { id: author.id } })
        }
      } catch (e) {
        console.error('Unable to resolve author id from email', e)
      }
    },

    goToAuthorById(author) {
      if (!author) return
      if (author.id) {
        this.$router.push({ name: 'AuthorPage', params: { id: author.id } })
      } else if (author.email) {
        this.goToAuthor(author)
      }
    },
  }
}
</script>

<style scoped>
.result-card-title {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 12px;
  white-space: normal !important;
}

.result-title-text {
  display: block;
  flex: 1 1 auto;
  min-width: 0;
  white-space: normal;
  overflow-wrap: anywhere;
  word-break: break-word;
  line-height: 1.35;
}

.result-doi-text {
  position: static;
  flex: 0 0 auto;
  max-width: min(38%, 280px);
  overflow-wrap: anywhere;
  word-break: break-word;
  text-align: right;
}

.result-description-wrap,
.result-description-text {
  white-space: normal !important;
  overflow-wrap: anywhere;
  word-break: break-word;
}

.result-description-text {
  margin: 0;
  display: -webkit-box;
  line-clamp: 10;
  -webkit-line-clamp: 10;
  -webkit-box-orient: vertical;
  overflow: hidden;
  text-overflow: ellipsis;
  line-height: 1.4;
}

.result-meta-line {
  display: flex;
  align-items: baseline;
  justify-content: space-between;
  gap: 12px;
}

.result-meta-left,
.result-meta-right {
  margin: 0 0 8px 0;
}

.result-meta-right {
  margin-left: auto;
  text-align: right;
  white-space: nowrap;
}

@media (max-width: 600px) {
  .result-card-title {
    flex-direction: column;
    align-items: flex-start;
    text-align: left;
  }

  .result-title-text {
    max-width: 100%;
    width: 100%;
    margin: 0;
  }

  .result-doi-text {
    max-width: 100%;
    width: 100%;
    text-align: left;
  }

  .result-meta-line {
    flex-direction: column;
    align-items: flex-start;
    gap: 4px;
  }

  .result-meta-right {
    margin-left: 0;
    text-align: left;
    white-space: normal;
  }
}

</style>
