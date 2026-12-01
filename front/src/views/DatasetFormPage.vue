<template>
  <DatasetForm 
  v-model:formData="formData" 
  :file_workflow="file_workflow" 
  :oldDatasetValues="originalDatasetValues"/>
</template>

<script>
import { useSnackbarStore } from '@/stores/snackbar'
import { useAuthStore } from '@/stores/authStore'
import api from '@/client/api'
import { useDatasetFormFunctions } from '@/composables/useDatasetFormFunctions'
import DatasetForm from '@/components/DatasetForm.vue'

export default {
  name: 'DatasetFormPage',
  components: { DatasetForm },
  props: {
    file_workflow: { type: String, default: 'addData' }
  },

  data() {
    return {
      formData: {},
      originalDatasetValues: null,
      loadedDatasetId: null,
      snackbar: null,
      authStore: null,
      mergeDataset: null,
    }
  },

  computed: {
    currentRouteFlow() {
      const name = this.$route.name
      if (name === 'ModifyDataset') return 'modifyData'
      if (name === 'AddDataset') return 'addData'
      return this.file_workflow || 'addData'
    },
    routeContextKey() {
      return `${this.currentRouteFlow}:${this.$route.params.id || ''}`
    }
  },

  created() {
    this.snackbar = useSnackbarStore()
    this.authStore = useAuthStore()
    this.mergeDataset = useDatasetFormFunctions().mergeDataset
  },

  mounted() {
    this.syncFormWithRoute()
  },

  watch: {
    routeContextKey() {
      this.syncFormWithRoute()
    }
  },

  methods: {
    async createEmptyFormData() {
      const user = this.authStore?.user || {}
      return {
        title: '',
        subtitle: '',
        project: '',
        language: 'English',
        authors: [
          {
            firstname: user.firstname || '',
            lastname: user.name || '',
            email: user.email || '',
            orcid: user.orcid_sub || '',
            institution: parseInt(user.institution) || '',
          }
        ],
        contributors: [],
        description: '',
        publisher: '187',
        scientificDomains: [''],
        measurements: [],
        noMeasurement: true,
        sampleType: [''],
        sampleDateType: 'date',
        sampleDate: [''], // Array of dates
        samplePeriods: [{ start: '', end: '' }], // Array of period objects
        samplingPoints: [{ name: '', coordinateSystem: 'WGS84 Greenwich', abbreviation: '', longitude: '', latitude: '', elevation: '', description: '' }],
        license: '',
        accessType: '',
        embargoDate: '',
        datasetFile: [],
        datasetFileOld: [],
        keywords: [''],
        earthPortalKeywords: [],
        fundings: [''],
        methodologyKeywords: [
          { keyword: '', description: '' }
        ],
        methodologyAcronyms: [{ acronym: '', description: '' }],
        citationDoi: [{ doi: '', author: '', title: '' }],
        igsn: '',
        swhid: '',
        RAiD: '',
        pidinst: '',
        grantid: '',
        additionalFields: []
      }
    },

    async initializeEmptyForm() {
      const data = await this.createEmptyFormData()
      this.formData = data
      this.originalDatasetValues = null
      this.loadedDatasetId = null
    },

    async syncFormWithRoute() {
      if (this.currentRouteFlow === 'modifyData') {
        const datasetId = this.$route.params.id
        if (datasetId && datasetId !== this.loadedDatasetId) {
          await this.loadDataset(datasetId)
        }
        return
      }

      await this.initializeEmptyForm()
    },

    async loadDataset(datasetId) {
      if (!datasetId) return

      try {
        this.formData = await this.createEmptyFormData()

        const response = await api.get('/api/data/searchById', { params: { datasetId } })
        if (!response.data || !response.data.result) {
          throw new Error(response.message || 'Dataset not found')
        }

        const dataset = response.data.result
        this.mergeDataset(dataset, { value: this.formData })
        this.loadedDatasetId = datasetId
        this.formData.draft = dataset.doi.split('-')[0] === 'DRAFT'
        // Store the DOI for draft auto-update capability
        if (this.formData.draft) {
          this.formData.draftDoi = dataset.doi
        }

        if (dataset.metadata?.auteur && dataset.metadata.auteur.length > 0) {
          try {
            const user = this.authStore?.user || {}
            const mappedAuthors = await Promise.all(dataset.metadata.auteur.map(async (auteur) => ({
              firstname: auteur.firstname || user.firstname || '',
              lastname: auteur.lastname || user.name || '',
              email: auteur.email || user.email || '',
              orcid: auteur.orcid || '',
              institution: auteur.institution || ''
            })))
            this.formData.authors.splice(0, this.formData.authors.length, ...mappedAuthors)
          } catch (error) {
            console.error('Failed to map authors institutions', error)
          }
        }
        this.formData.contributors = Array.isArray(dataset.metadata?.contributors)
          ? dataset.metadata.contributors.map(contributor => ({ ...contributor }))
          : []

        const keywords = dataset.metadata?.keywords
        if (keywords) {
          this.formData.keywords.splice(0, this.formData.keywords.length, ...keywords)
        }
        this.formData.earthPortalKeywords = Array.isArray(dataset.metadata?.earthPortalKeywords)
          ? [...dataset.metadata.earthPortalKeywords]
          : []

        if (dataset.doc && dataset.doc.length > 0) {
          this.formData.datasetFileOld.splice(0, this.formData.datasetFileOld.length)
          dataset.doc.forEach((doc) => {
            const url = doc.download_url
            this.formData.datasetFileOld.push({
              name: doc.original || doc.name || doc.saved || 'file',
              url,
              saved: doc.saved || null,
              missing: !!doc.missing_file,
              _deleted: false
            })
          })
        }

        if (dataset.metadata?.sampleDateType) {
          this.formData.sampleDateType = dataset.metadata.sampleDateType
          if (dataset.metadata.sampleDateType === 'date' && dataset.metadata.sampleDate) {
            const arr = Array.isArray(dataset.metadata.sampleDate) ? dataset.metadata.sampleDate : [dataset.metadata.sampleDate]
            this.formData.sampleDate = arr.filter(d => typeof d === 'string' && d)
          }
          if (dataset.metadata.sampleDateType === 'period' && dataset.metadata.samplePeriods) {
            const arr = Array.isArray(dataset.metadata.samplePeriods) ? dataset.metadata.samplePeriods : [dataset.metadata.samplePeriods]
            this.formData.samplePeriods = arr.filter(p => p && typeof p === 'object' && 'start' in p && 'end' in p)
          }
        }

        if (dataset.metadata?.sampleType) {
          const arr = Array.isArray(dataset.metadata.sampleType) ? dataset.metadata.sampleType : [dataset.metadata.sampleType]
          this.formData.sampleType = arr.filter(s => typeof s === 'string' && s)
        }

        this.snackbar.trigger({ message: 'Dataset loaded successfully!', color: 'success', icon: 'mdi-check' })
      } catch (error) {
        console.error('Error loading dataset:', error)
        if (error.response && error.response.status === 404) {
          this.snackbar.trigger({ message: 'Dataset not found', color: 'error', icon: 'mdi-close' })
        }
        else if (error.response && error.response.status === 403) {
          this.snackbar.trigger({ message: 'You do not have permission to access this dataset', color: 'error', icon: 'mdi-close' })
        } 
        else {
          this.snackbar.trigger({ message: 'Failed to load dataset', color: 'error', icon: 'mdi-close' })
        }
      } finally {
        this.originalDatasetValues = JSON.parse(JSON.stringify(this.formData))
      }
    }
  }
}
</script>

<style scoped>
/* minimal page-level styles (none) */
</style>
