<template>
  <v-container fluid class="py-8">
    <v-card-title class="text-h4 text-center">
      <v-icon class="me-2">mdi-file-eye-outline</v-icon>
      <b>Reviewing Dashboard</b>
    </v-card-title>
    <v-card-subtitle class="text-center mb-4">
      Manage and review submitted datasets for quality and compliance
    </v-card-subtitle>

    <v-row v-if="loading" class="justify-center">
      <v-col cols="auto">
        <v-progress-circular indeterminate></v-progress-circular>
      </v-col>
    </v-row> 

    <div v-if="!loading && (filteredUnreviewedDatasets.length !== 0 || filteredReviewedDatasets.length !== 0)">
      <v-row class="mb-4">
        <v-col>
          <v-text-field
            v-model="search"
            label="Search datasets"
            prepend-inner-icon="mdi-magnify"
            clearable
          ></v-text-field>
        </v-col>
      </v-row>

      <!-- Unreviewed Datasets-->
      <v-card-title v-if="!loading && filteredUnreviewedDatasets.length !== 0">
        <v-icon class="me-2">mdi-file-eye-outline</v-icon>
        <b>Unreviewed Datasets</b>
      </v-card-title>
      <v-row v-if="!loading && filteredUnreviewedDatasets.length !== 0" class="justify-center">
        <v-col>
          <v-data-table
            :headers="headers"
            :items="filteredUnreviewedDatasets"
            :loading="loading"
            class="elevation-1"
            @click:row="openDatasetDetails"
          >
            <template v-slot:item.title="{ item }">
            <div class="title-cell">
              {{ item.title.length > 100 ? item.title.slice(0, 100) + '...' : item.title }}
            </div>
          </template>

            <template v-slot:item.authors="{ item }">
              {{ formatAuthors(item.authors) }}
            </template>

            <template v-slot:item.createdAtSort="{ item }">
              {{ item.createdAtLabel }}
            </template>
            
            <template v-slot:item.reviewedAtSort="{ item }">
              {{ item.reviewedAtLabel }}
            </template>

            <template v-slot:item.reviewed="{ item }">
              <v-icon :color="item.reviewed ? 'success' : 'error'">
                {{ item.reviewed ? 'mdi-check-circle' : 'mdi-close-circle' }}
              </v-icon>
            </template>

            <template v-slot:item.reviewedBy="{ item }">
              {{ item.reviewedBy ? item.reviewedBy : '-' }}
            </template>

            <template v-slot:item.actions="{ item }">
              <v-btn 
                color="success"
                size="small"
                variant="outlined"
                @click.stop="confirmReviewDialog=true;fetchDetails(item.id); dataset = item">
                Accept review
              </v-btn>
              <v-btn 
                size="small"
                color="warning"
                variant="outlined"
                @click.stop="unreviewDialog=true;fetchDetails(item.id); dataset = item">
                Deny review
              </v-btn>
            </template>
          </v-data-table>
        </v-col>
      </v-row>

      <v-divider v-if="!loading && filteredReviewedDatasets.length !== 0 && filteredUnreviewedDatasets.length !== 0" variant="dotted" class="my-4"></v-divider>
      
      <!-- Reviewed Datasets-->
      <v-card-title v-if="!loading && filteredReviewedDatasets.length !== 0">
        <v-icon class="me-2">mdi-file-check-outline</v-icon>
        <b>Reviewed Datasets</b>
      </v-card-title>
      <v-row v-if="!loading && filteredReviewedDatasets.length !== 0" class="justify-center">
        <v-col>
          <v-data-table
            :headers="headers"
            :items="filteredReviewedDatasets"
            :loading="loading"
            class="elevation-1"
            @click:row="openDatasetDetails"
          >
          <template v-slot:item.title="{ item }">
            <div class="title-cell">
              {{ item.title.length > 100 ? item.title.slice(0, 100) + '...' : item.title }}
            </div>
          </template>

            <template v-slot:item.authors="{ item }">
              {{ formatAuthors(item.authors) }}
            </template>

            <template v-slot:item.createdAtSort="{ item }">
              {{ item.createdAtLabel }}
            </template>
            
            <template v-slot:item.reviewedAtSort="{ item }">
              {{ item.reviewedAtLabel }}
            </template>

            <template v-slot:item.reviewed="{ item }">
              <v-icon :color="item.reviewed ? 'success' : 'error'">
                {{ item.reviewed ? 'mdi-check-circle' : 'mdi-close-circle' }}
              </v-icon>
            </template>

            <template v-slot:item.reviewedBy="{ item }">
              {{ item.reviewedBy ? item.reviewedBy : '-' }}
            </template>

            <template v-slot:item.actions="{ item }">
              <v-btn 
                  v-if="admin"
                  size="small"
                  color="warning"
                  variant="outlined"
                  @click.stop="unreviewDialog=true, fetchDetails(item.id), dataset = item">
                Deny review
              </v-btn>
              <i v-else>
                no action available
              </i>
            </template>
          </v-data-table>
        </v-col>
      </v-row>
    </div>
    <div v-else-if="!loading">
      <v-card-text class="text-center mb-4">
        <p class="font-italic">No dataset found in your scientific domain.</p>
      </v-card-text>
    </div>
    
  </v-container>

  <!-- Confirm Unreview Dialog -->
  <v-dialog v-model="unreviewDialog" max-width="700">
    <v-card>
      <v-card-title class="d-flex justify-center">
        <v-icon class="mr-2">mdi-close</v-icon>
        {{dataset.reviewed ? 'Cancel Review' : 'Deny Review'}}
      </v-card-title>
      <v-divider></v-divider>
      <v-card-text>
        <div>Explain briefly to the author(s) why you are {{dataset.reviewed ? 'canceling' : 'denying'}} the review:</div>
        <v-spacer class="my-2"></v-spacer>
        <v-textarea
          label="Reason for denial"
          v-model="reviewMessage"
          rows="4"
          outlined
        ></v-textarea>
        <div>Choose a card to pinpoint what is wrong:</div>
        <v-spacer class="my-2"></v-spacer>
        <div v-for="field in reviewfield" :key="field" class="selected-field">
          <v-row class="align-center" no-gutters>
            <v-col cols="12" md="4" class="d-flex align-center">
              {{ field }} :
            </v-col>
            <v-col cols="12" md="7">
              <v-textarea
                label="What is wrong with this field?"
                v-model="messageField[field]"
                rows="1"
                outlined
              ></v-textarea>
            </v-col>
            <v-col cols="12" md="1">
              <v-icon color="error" @click="removeFieldFromReview(field)" style="cursor:pointer;" title="Remove this field from the review comment">mdi-delete</v-icon>
            </v-col>
          </v-row>
        </div>

        <div style="display:flex; flex-wrap:wrap; gap:12px; margin-top:12px;">
          <v-card
            v-for="(field, index) in fields"
            :key="field"
            :class="['review-card', reviewMessage.includes(field) ? 'selected' : '']"
            @click="reviewfield.push(field)"
          >
            <v-card-text v-if="field!='additionalFields'">{{ prettyCard(field) }}</v-card-text>
          </v-card>

          <v-card v-if="fields['additionalFields'] && fields['additionalFields'].length > 0"
            v-for="(field, index) in fields['additionalFields'] || []"
            :class="['review-card', reviewMessage.includes(field) ? 'selected' : '']"
            :key="index"
            @click="reviewfield.push(field.name)"
          >
            <v-card-text>{{ prettyCard(field.name) }}</v-card-text>
          </v-card>

          <v-card 
            v-for="(file, index) in files" 
            :key="index" 
            :class="['review-card', reviewMessage.includes(file) ? 'selected' : '']" 
            @click="reviewfield.push(file)"
          >
            <v-card-text>{{ file }}</v-card-text>
          </v-card>

        </div>
      </v-card-text>
      <v-divider></v-divider>
      <v-card-actions>
        <v-spacer></v-spacer>
        <v-btn variant="text" text @click="unreviewDialog=false">Cancel</v-btn>
        <v-btn color="error" @click="unreview">{{dataset.reviewed ? 'Cancel review' : 'Deny review'}}</v-btn>
      </v-card-actions>
    </v-card>
  </v-dialog>

  <!-- Confirm Review Dialog -->
  <v-dialog v-model="confirmReviewDialog" max-width="400">
    <v-card>
      <v-card-title class="d-flex justify-center">
        <v-icon class="mr-2">mdi-check</v-icon>
        Review Dataset
      </v-card-title>
      <v-divider></v-divider>
      <v-card-text>
        <div>Are you sure you want to mark this dataset as reviewed?</div>
      </v-card-text>
      <v-divider></v-divider>
      <v-card-actions>
        <v-spacer></v-spacer>
        <v-btn variant="text" text @click="confirmReviewDialog=false">Cancel</v-btn>
        <v-btn color="primary" @click="review">Mark as Reviewed</v-btn>
      </v-card-actions>
    </v-card>
  </v-dialog>
</template>

<script>
import { useAuthStore } from '@/stores/authStore'
import { useSnackbarStore } from '@/stores/snackbar'
import { useRouter } from 'vue-router'
import api from '@/client/api'

export default {
  name: 'Review',
  data() {
    return {
        router: useRouter(),
        reviewDialog: false,
        confirmReviewDialog: false,
        unreviewDialog: false,
        reviewMessage: '',
        messageField: {},
        reviewfield: [],
        fields: [],
        files: [],
        dataset: {},
        allDatasets: [],
        reviewedDatasets: [],
        unreviewedDatasets: [],
        loading: false,
        search: '',
        headers: [
            { title: 'Title', value: 'title', width: '100%', sortable: true},
            { title: 'Scientific Domain', value: 'formatCategory', sortable: true },
            { title: 'Authors', value: 'authors', sortable: true },
            { title: 'DOI', value: 'doi', sortable: true },
            { title: 'Created At', value: 'createdAtSort', sortable: true },
            { title: 'Review Done', value: 'reviewed', sortable: true },
            { title: 'Review Date', value: 'reviewedAtSort', sortable: true },
            { title: 'Reviewed By', value: 'reviewedBy', sortable: true },
            { title: 'Action', value: 'actions', sortable: false },
        ],
    }
  },
  computed: {
    authStore() {
      return useAuthStore()
    },
    snackbar() {
      return useSnackbarStore()
    },
    admin() {
      return this.authStore.user.roles.includes('ROLE_ADMIN') || this.authStore.user.roles.includes('ROLE_RESTRICTED_ADMIN')
    },
    userEmail() {
      return this.authStore.user.email
    },
    filteredReviewedDatasets() {
      if (!this.search) {
        return this.reviewedDatasets
      }
      if(!this.reviewedDatasets || this.reviewedDatasets.length === 0) {
        return []
      }
      const searchTerm = this.search.toLowerCase()
      return this.reviewedDatasets.filter(dataset => this.matchesSearch(dataset, searchTerm))
    },
    filteredUnreviewedDatasets() {
      if (!this.search) {
        return this.unreviewedDatasets
      }
      if(!this.unreviewedDatasets || this.unreviewedDatasets.length === 0) {
        return []
      }
      const searchTerm = this.search.toLowerCase()
      return this.unreviewedDatasets.filter(dataset => this.matchesSearch(dataset, searchTerm))
    },
  },
  mounted() {
    this.checkReviewerAccess()
    this.fetchDatasets()
  },
  methods: {
    async review() {
      try{
        const response = await api.post(`/api/data/review/${this.dataset.id}`, { status: true, message: '', reviewer: this.userEmail })
        if (response && response.status === 200) {
          if (this.dataset) this.dataset.reviewed = true
          this.reviewDialog = false
          this.snackbar.trigger({ message: 'Dataset marked as reviewed', color: 'success' })
        } 
      } 
      catch (e) {
          const errorText = String(e?.response?.data?.error)
          if (errorText.includes('Failed to send review notification email:')){
            if (this.dataset) this.dataset.reviewed = true
            this.reviewDialog = false
            this.snackbar.trigger({ message: 'Dataset marked as reviewed, but failed to send notification email to the authors. Please contact the authors to inform them about the review.', color: 'warning' })
          }
          else{
            this.snackbar.trigger({ message: 'Failed to mark dataset as reviewed: ' + errorText, color: 'error' })
          }
      }
      this.confirmReviewDialog = false
      this.reviewDialog = false
      // Refresh the datasets after review
      this.fetchDatasets()
    },
    async unreview() {
      try{
        if (this.reviewfield.length === 0 && !this.reviewMessage) {
          this.snackbar.trigger({ message: 'Please provide a reason for denying/canceling the review, and optionally select fields to specify what is wrong with the dataset.', color: 'warning' })
          return
        }
          let finalMessage = this.reviewMessage
          if (this.reviewfield.length > 0) {
            finalMessage += '\nDetails about the rejection: \n'
          }
          this.reviewfield.forEach(field => {
            const fieldMessage = this.messageField[field] ? `\n- ${field}: ${this.messageField[field]}` : `\n- ${field}`
            finalMessage += fieldMessage
          })
          const response = await api.post(`/api/data/review/${this.dataset.id}`, { status: false, message: finalMessage, reviewer: this.userEmail })
          if (response && response.status === 200) {
            if (this.dataset) this.dataset.reviewed = false
            this.unreviewDialog = false
            this.reviewMessage = ''
            this.snackbar.trigger({ message: 'Dataset marked as unreviewed', color: 'warning' })
          }
      }
      catch (e) {
        const errorText = String(e?.response?.data?.error)
        if (errorText.includes('Failed to send review notification email:')){
          if (this.dataset) this.dataset.reviewed = false
          this.unreviewDialog = false
          this.reviewMessage = ''
          this.snackbar.trigger({ message: 'Dataset marked as unreviewed, but failed to send notification email to the authors. Please contact the authors to inform them about the review.', color: 'warning' })
        }
        else{
          this.snackbar.trigger({ message: 'Failed to mark dataset as unreviewed: ' + errorText, color: 'error' })
        }
      }
      this.reviewfield = []
      this.messageField = {}
      this.unreviewDialog = false
      this.reviewMessage = ''
      this.reviewDialog = false
      // Refresh the datasets after unreview
      this.fetchDatasets()
    },
    toSearchableString(value) {
      if (value === null || value === undefined) return ''

      if (Array.isArray(value)) {
        return value
          .map((entry) => {
            if (!entry) return ''
            if (typeof entry === 'string') return entry
            if (entry.name) return entry.name
            const first = entry.firstname || entry.givenName || entry.givenname || ''
            const last = entry.lastname || entry.familyName || entry.sn || ''
            return `${first} ${last}`.trim()
          })
          .filter(Boolean)
          .join(' ')
      }

      return String(value)
    },
    matchesSearch(dataset, searchTerm) {
      const searchableFields = [
        dataset?.title,
        dataset?.doi,
        dataset?.authors,
        dataset?.reviewedBy,
        dataset?.scientificDomain,
      ]

      return searchableFields.some((field) =>
        this.toSearchableString(field).toLowerCase().includes(searchTerm)
      )
    },
    checkReviewerAccess() {
      if (!this.authStore.user.roles.includes('ROLE_ADMIN') && !this.authStore.user.roles.includes('ROLE_RESTRICTED_ADMIN') && !this.authStore.user.roles.includes('ROLE_REVIEWER')) {
        this.$router.push('/')
      }
    },
    async fetchDatasets(){
        this.loading = true
        
        try {
          let pageSize=1000
          let page=0
          let total
          this.allDatasets =[]
          do {
            page=page+1
            const response = await api.get('/api/data/fetchreview', { params: { currentUser: this.authStore.user.id, page: page, pageSize: pageSize } })
            this.allDatasets = this.allDatasets.concat(response.data.datasets)
            total=response.data.total
          }while(total/pageSize>=page)
          this.allDatasets.forEach(dataset => {
            dataset.formatCategory = this.formatCategory(dataset.scientificDomain)
            dataset.createdAtSort = this.getTimestamp(dataset.CreatedAt)
            dataset.createdAtLabel = this.formatedDate(dataset.CreatedAt)
            dataset.reviewedAtSort = this.getTimestamp(dataset.reviewedAt)
            dataset.reviewedAtLabel = this.formatedDate(dataset.reviewedAt)
          })
          this.reviewedDatasets = this.allDatasets.filter(dataset => dataset.reviewed === true);
          this.unreviewedDatasets = this.allDatasets.filter(dataset => dataset.reviewed === false);
        } catch (error) {
            console.error('Error fetching datasets:', error)
        } finally {
            this.loading = false
        }

    },
    async fetchDetails(datasetId) {
      try {
        const response = await api.get(`/api/data/details/${datasetId}`)
        if (response && response.status === 200) {
          this.fields = response.data.fields 
          this.files = response.data.files
        }
      } catch (error) {
        console.error('Error fetching dataset details:', error)
      }
    },
    formatAuthors(authors) {
      if (!authors) return '-'

      if (Array.isArray(authors)) {
        const formatted = authors
          .map((author) => {
            if (!author) return null
            if (typeof author === 'string') return author.trim() || null
            if (author.name) return author.name.trim()
            const first = author.firstname || author.givenName || author.givenname || ''
            const last = author.lastname || author.familyName || author.sn || ''
            const full = `${first} ${last}`.trim()
            return full || null
          })
          .filter(Boolean)

        return formatted.length > 0 ? formatted.map(n => `${n}`).join(', ') : '-'
      }

      if (typeof authors === 'string') return `${authors}`

      return '-'
    },
    formatedDate(dateStr) {
      if (!dateStr) return '-'
      const date = new Date(dateStr)
      return isNaN(date) ? '-' : date.toLocaleDateString()
    },
    getTimestamp(dateStr) {
      if (!dateStr) return 0
      const date = new Date(dateStr)
      return Number.isNaN(date.getTime()) ? 0 : date.getTime()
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
    openDatasetDetails(event, row) {
      if (row && row.item && row.item.doi) {
        this.router.push({ path: `/data/show/${row.item.doi}` })
      }
    },
    removeFieldFromReview(field) {
      this.reviewfield = this.reviewfield.filter(f => f !== field)
    },
    prettyCard(field) {
      if (field === 'citationDOI') return 'Citation DOI'
      if (field === 'accessType') return 'Access Type'
      if (field === 'author') return 'Authors'
      if (field === 'scientificDomain') return 'Scientific Domain'

      return field.charAt(0).toUpperCase() + field.slice(1)
    },
  }
}

</script>

<style scoped>

h1 {
  margin-bottom: 20px;
}

.role-item {
  border-radius: 4px;
  margin-bottom: 8px;
  transition: background-color 0.2s;
  cursor: pointer;
}

.role-item:hover {
  background-color: #424242;
}

.selected-role {
  background-color: #424242 !important;
  border-left: 4px solid #2196f3;
}

.admin-role {
  color: #FF5252;
  font-weight: 600;
}

.title-cell {
  max-width: 500px;
  white-space: normal;
  word-break: break-word;
}
</style>
