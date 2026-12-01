<template>
  <v-dialog v-model="showDialog" max-width="1200px" class="metadata-help-dialog">
    <v-card class="h-100">
      <!-- Header -->
      <v-card-title class="d-flex justify-center">
          <v-icon class="mr-2">mdi-auto-fix</v-icon>
          Metadata Help
      </v-card-title>

      <v-divider></v-divider>

      <!-- Content -->
      <v-card-text class="pa-4">
        <v-tabs v-model="activeTab" color="primary" class="mb-4" show-arrows>
          <v-tab value="similar">
            <v-icon size="small" class="mr-2">mdi-magnify</v-icon>
            Similar datasets
          </v-tab>
          <v-tab value="yours">
            <v-icon size="small" class="mr-2">mdi-account</v-icon>
            Your datasets
          </v-tab>
          <v-tab value="templates">
            <v-icon size="small" class="mr-2">mdi-file-document-edit</v-icon>
            Import template
          </v-tab>
        </v-tabs>

        <v-window v-model="activeTab">
          <v-window-item value="similar">

            <!-- Loading State -->
            <div v-if="loading" class="d-flex justify-center align-center" style="min-height: 300px">
              <div class="text-center">
                <v-progress-circular
                  indeterminate
                  color="primary"
                  size="64"
                  class="mb-4"
                ></v-progress-circular>
                <p>Loading metadata help results...</p>
              </div>
            </div>

            <!-- Empty State -->
            <v-alert
              v-else-if="results.length === 0"
              type="warning"
              variant="tonal"
              class="mb-4"
            >
              <v-icon size="large" class="mb-2">mdi-magnify-close</v-icon>
              <div>
                <div class="text-h6">No results found</div>
                <div>Try filling in more metadata fields to get better search results.</div>
              </div>
            </v-alert>

            <!-- Results Table -->
            <div v-else class="table-container">
              <v-data-table
                :headers="headers"
                :items="sortableResults"
                class="elevation-1"
                item-key="id"
                density="comfortable"
              >
                <!-- Action Column (Select Button) -->
                <template #item.action="{ item }">
                  <v-btn
                    size="small"
                    color="primary"
                    variant="outlined"
                    @click="selectDataset(item)"
                  >
                    <v-icon size="small" class="mr-1">mdi-check-circle</v-icon>
                    Choose
                  </v-btn>
                  <v-btn
                    size="small"
                    color="primary"
                    variant="outlined"
                    @click="exportTemplate(item)"
                  >
                    <v-icon size="small" class="mr-1">mdi-file-export</v-icon>
                    Export template
                  </v-btn>
                </template>

                <!-- Title Column -->
                <template #item.title="{ item }">
                  <span class="text-subtitle-2 font-weight-bold">{{ item.title || '-' }}</span>
                </template>

                <!-- Description Column -->
                <template #item.description="{ item }">
                  <span class="text-caption">{{ truncateText(item.description, 50) || '-' }}</span>
                </template>

                <!-- Category Column -->
                <template #item.category="{ item }">
                  <span>{{ formatCategory(item.category) }}</span>
                </template>

                <!-- Authors Column -->
                <template #item.auteurs="{ item }">
                  <span>{{ formatAuthors(item.auteurs) || '-' }}</span>
                </template>

                <!-- Creation Date Column -->
                <template #item.dateSort="{ item }">
                  <span>{{ item.dateLabel || '-' }}</span>
                </template>

                <!-- Sample Date Column -->
                <template #item.sampleDateSort="{ item }">
                  <div>
                    <div
                    v-if="item.sampleDateRows && item.sampleDateRows.length < 3"
                      :title="item.sampleDateRows.join(', ')"
                    >
                      {{ item.sampleDateRows.join(', ') }}
                    </div>
                    <div
                      v-else-if="item.sampleDateRows && item.sampleDateRows.length >= 3"
                      :title="item.sampleDateRows.join(', ')"
                    >
                      {{ item.sampleDateRows.slice(0, 3).join(', ') }} ...
                    </div>
                    <div v-else>-</div>
                  </div>
                </template>

                <!-- Institution Column -->
                <template #item.institution="{ item }">
                  <span>{{ formatInstitution(getRowData(item).institution) }}</span>
                </template>

                <!-- DOI Column -->
                <template #item.doi="{ item }">
                  <a v-if="item.doi" :href="`https://doi.org/${item.doi}`" target="_blank" class="text-decoration-none">
                    {{ item.doi }}
                    <v-icon size="x-small" class="ml-1">mdi-open-in-new</v-icon>
                  </a>
                  <span v-else>-</span>
                </template>
              </v-data-table>
            </div>
          </v-window-item>

          <v-window-item value="yours">
            <!-- Loading State -->
            <div v-if="userLoading" class="d-flex justify-center align-center" style="min-height: 300px">
              <div class="text-center">
                <v-progress-circular
                  indeterminate
                  color="primary"
                  size="64"
                  class="mb-4"
                ></v-progress-circular>
                <p>Loading your datasets...</p>
              </div>
            </div>

            <!-- Empty State -->
            <v-alert
              v-else-if="userResults.length === 0"
              type="warning"
              variant="tonal"
              class="mb-4"
            >
              <v-icon size="large" class="mb-2">mdi-magnify-close</v-icon>
              <div>
                <div class="text-h6">No datasets found</div>
                <div>You have not uploaded any datasets yet.</div>
              </div>
            </v-alert>

            <!-- Results Table -->
            <div v-else class="table-container">
              <v-data-table
                :headers="headers"
                :items="sortableUserResults"
                class="elevation-1"
                item-key="id"
                density="comfortable"
              >
                <!-- Action Column (Select Button) -->
                <template #item.action="{ item }">
                  <v-btn
                    size="small"
                    color="primary"
                    variant="outlined"
                    @click="selectDataset(item)"
                  >
                    <v-icon size="small" class="mr-1">mdi-check-circle</v-icon>
                    Choose
                  </v-btn>
                  <v-btn
                    size="small"
                    color="primary"
                    variant="outlined"
                    @click="exportTemplate(item)"
                  >
                    <v-icon size="small" class="mr-1">mdi-file-export</v-icon>
                    Export template
                  </v-btn>
                </template>

                <!-- Title Column -->
                <template #item.title="{ item }">
                  <span class="text-subtitle-2 font-weight-bold">{{ item.title || '-' }}</span>
                </template>

                <!-- Description Column -->
                <template #item.description="{ item }">
                  <span class="text-caption">{{ truncateText(item.description, 50) || '-' }}</span>
                </template>

                <!-- Category Column -->
                <template #item.category="{ item }">
                  <span>{{ formatCategory(item.category) }}</span>
                </template>

                <!-- Authors Column -->
                <template #item.auteurs="{ item }">
                  <span>{{ formatAuthors(item.auteurs) || '-' }}</span>
                </template>

                <!-- Creation Date Column -->
                <template #item.dateSort="{ item }">
                  <span>{{ item.dateLabel || '-' }}</span>
                </template>

                <!-- Sample Date Column -->
                <template #item.sampleDateSort="{ item }">
                  <div>
                    <div
                      v-for="(sampleRow, sampleIndex) in item.sampleDateRows"
                      :key="`${getRowData(item).id || 'sample'}-${sampleIndex}`"
                    >
                      {{ sampleRow }}
                    </div>
                  </div>
                </template>

                <!-- Institution Column -->
                <template #item.institution="{ item }">
                  <span>{{ formatInstitution(getRowData(item).institution) }}</span>
                </template>

                <!-- DOI Column -->
                <template #item.doi="{ item }">
                  <a v-if="item.doi" :href="`https://doi.org/${item.doi}`" target="_blank" class="text-decoration-none">
                    {{ item.doi }}
                    <v-icon size="x-small" class="ml-1">mdi-open-in-new</v-icon>
                  </a>
                  <span v-else>-</span>
                </template>
              </v-data-table>
            </div>
          </v-window-item>

          <v-window-item value="templates">
            <div class="d-flex flex-column align-center justify-center" style="min-height: 300px">
              <div
                class="file-dropzone mb-4"
                :class="{ 'file-dropzone--active': isModifyDropzoneDragging }"
                role="button"
                tabindex="0"
                @click="openModifyFileDialog"
                @keydown.enter.prevent="openModifyFileDialog"
                @keydown.space.prevent="openModifyFileDialog"
                @dragenter.prevent="isModifyDropzoneDragging = true"
                @dragover.prevent="isModifyDropzoneDragging = true"
                @dragleave.prevent="isModifyDropzoneDragging = false"
                @drop.prevent="onModifyDrop"
              >
                <v-icon size="32" color="primary" class="mb-2">mdi-tray-arrow-down</v-icon>
                <div class="text-body-1 font-weight-medium">Drag and drop JSON file here</div>
                <div class="text-caption text-medium-emphasis">or click this area to browse files</div>
                <input
                  ref="modifyFileInputRef"
                  type="file"
                  multiple
                  class="d-none"
                  @change="onModifyFileInputChange"
                />
              </div>
              <div class="text-caption text-medium-emphasis">
                tips : You can go to any dataset and download the metadata as json to use here.
              </div>
            </div>
          </v-window-item>
        </v-window>
      </v-card-text>

      <!-- Footer -->
      <v-divider></v-divider>
      <v-card-actions class="pa-4">
        <v-spacer></v-spacer>
        <v-btn
          variant="text"
          @click="showDialog = false"
        >
          Close
        </v-btn>
      </v-card-actions>
    </v-card>
  </v-dialog>
</template>

<script setup>
import { ref, computed, watch } from 'vue'
import { useInstitutionStore } from '@/stores/institutionStore'
import api from '@/client/api'
import { useSnackbarStore } from '@/stores/snackbar'
import { buildCleanExport } from '@/utils/metadataTemplate'
import { processMetadata } from '@/utils/processMetadata'

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false
  },
  results: {
    type: Array,
    default: () => []
  },
  userResults: {
    type: Array,
    default: () => []
  },
  loading: {
    type: Boolean,
    default: false
  },
  userLoading: {
    type: Boolean,
    default: false
  },
  query: {
    type: String,
    default: ''
  }
})

const emit = defineEmits(['update:modelValue', 'dataset-selected', 'template-file-selected'])

const showDialog = computed({
  get: () => props.modelValue,
  set: (value) => emit('update:modelValue', value)
})

const institutionStore = useInstitutionStore()
const snackbar = useSnackbarStore()
const activeTab = ref('similar')
const isModifyDropzoneDragging = ref(false)
const modifyFileInputRef = ref(null)
const getRowData = (item) => item?.raw || item || {}

const toSortableRows = (items) => {
  return (Array.isArray(items) ? items : []).map((item) => {
    const row = getRowData(item)
    return {
      ...row,
      dateSort: getTimestamp(row.date),
      dateLabel: row.date ? formatDate(row.date) : '-',
      sampleDateSort: getSampleDateSortTimestamp(row),
      sampleDateRows: formatSampleDateRows(row),
    }
  })
}

const sortableResults = computed(() => toSortableRows(props.results))
const sortableUserResults = computed(() => toSortableRows(props.userResults))

watch(
  () => [props.results, props.userResults],
  async ([results, userResults]) => {
    const allItems = [...(results || []), ...(userResults || [])]
    const ids = allItems.flatMap(item => normalizeInstitutionIds(item?.institution))
    if (ids.length > 0) {
      await institutionStore.preloadNames(ids)
    }
  },
  { immediate: true, deep: true }
)

/**
 * Handle dataset selection from table row
 * Finds and emits the complete dataset object from results array
 */
const selectDataset = (item) => {
  const rowData = getRowData(item)
  // Find the complete item from results array to ensure all data is included
  const completeItem = [...(props.results || []), ...(props.userResults || [])].find(r => r.id === rowData.id)
  if (completeItem) {
    emit('dataset-selected', completeItem)
  } else {
    // Fallback to the passed item if exact match not found
    emit('dataset-selected', rowData)
  }
}

const sanitizeFilename = (value) => {
  return String(value || 'metadata-template')
    .trim()
    .replace(/[^a-z0-9-_\.]+/gi, '_')
}

const downloadJsonFile = (data, filename) => {
  const json = JSON.stringify(data, null, 2)
  const blob = new Blob([json], { type: 'application/json;charset=utf-8' })
  const url = URL.createObjectURL(blob)
  const link = document.createElement('a')

  link.href = url
  link.download = filename
  document.body.appendChild(link)
  link.click()
  document.body.removeChild(link)
  URL.revokeObjectURL(url)
}

// Same pipeline as the "download metadata" JSON button of the dataset page
const exportTemplate = async (item) => {
  const rowData = getRowData(item)
  try {
    const response = await api.get('/api/data/searchById', {
      params: { datasetId: rowData.id, metadataLoad: true }
    })
    const dataset = response?.data?.result
    if (!dataset) throw new Error('Invalid response format')

    const processed = await processMetadata(dataset.metadata || {}, dataset.categories)
    const template = buildCleanExport(processed, dataset)
    const fileBaseName = sanitizeFilename(processed.title || rowData?.title || 'metadata-template')
    downloadJsonFile(template, `dataset-${dataset.id}-${fileBaseName}-metadata.json`)
  } catch (error) {
    console.error('Failed to export template', error)
    snackbar.trigger({ message: 'Failed to export template', color: 'error', icon: 'mdi-close' })
  }
}

const emitSelectedTemplateFile = (files) => {
  const fileList = Array.from(files || [])
  const selectedFile = fileList.find(file => String(file?.name || '').toLowerCase().endsWith('.json')) || fileList[0] || null

  if (selectedFile) {
    emit('template-file-selected', selectedFile)
  }
}

const openModifyFileDialog = () => {
  if (modifyFileInputRef.value) modifyFileInputRef.value.click()
}

const onModifyFileInputChange = (event) => {
  emitSelectedTemplateFile(event.target.files)
  event.target.value = ''
}

const onModifyDrop = (event) => {
  isModifyDropzoneDragging.value = false
  emitSelectedTemplateFile(event.dataTransfer?.files)
}

// Table headers configuration
const headers = [
  { title: 'Action', value: 'action', sortable: false, align: 'start' },
  { title: 'Title', value: 'title', sortable: true },
  { title: 'Description', value: 'description', sortable: false },
  { title: 'Category', value: 'category', sortable: true },
  { title: 'Author(s)', value: 'auteurs', sortable: true },
  { title: 'Creation Date', value: 'dateSort', sortable: true },
  { title: 'Sampling Dates', value: 'sampleDateSort', sortable: true },
  { title: 'Institutions', value: 'institution', sortable: true },
  { title: 'DOI', value: 'doi', sortable: true }
]

const getTimestamp = (value) => {
  if (!value) return 0
  const parsedDate = new Date(value)
  return Number.isNaN(parsedDate.getTime()) ? 0 : parsedDate.getTime()
}

/**
 * Format date to locale string
 */
const formatDate = (date) => {
  if (!date) return ''
  try {
    const parsedDate = new Date(date)
    if (Number.isNaN(parsedDate.getTime())) return String(date)
    return parsedDate.toLocaleDateString()
  } catch {
    return date
  }
}

const normalizeSampleValues = (value) => {
  if (Array.isArray(value)) {
    return value
      .map((entry) => {
        if (entry === null || entry === undefined) return null
        if (typeof entry === 'string' || typeof entry === 'number') {
          return String(entry).trim() !== '' ? entry : null
        }
        if (typeof entry === 'object') {
          return entry.sampleDate || entry.date || entry.start || entry.end || null
        }
        return null
      })
      .filter(Boolean)
  }

  if (value === null || value === undefined) return []

  if (typeof value === 'object') {
    const singleValue = value.sampleDate || value.date || value.start || value.end || null
    return singleValue ? [singleValue] : []
  }

  if (String(value).trim() === '') return []
  return [value]
}

const normalizeSamplePeriodRanges = (value) => {
  if (Array.isArray(value)) {
    return value
      .map((entry) => {
        if (!entry || typeof entry !== 'object') return null
        const start = entry.start
        const end = entry.end
        return start || end ? { start, end } : null
      })
      .filter(Boolean)
  }

  if (!value || typeof value !== 'object') return []

  const start = value.start
  const end = value.end
  return start || end ? [{ start, end }] : []
}

const formatSampleDateRows = (item) => {
  const sampleDates = normalizeSampleValues(item?.sampleDate)
  if (sampleDates.length > 0) {
    return sampleDates.map(date => formatDate(date))
  }

  const periodRanges = normalizeSamplePeriodRanges(item?.samplePeriods)
  if (periodRanges.length > 0) {
    return periodRanges.map(({ start, end }) => {
      const startDate = start ? formatDate(start) : ''
      const endDate = end ? formatDate(end) : ''
      if (startDate && endDate) return `${startDate} to ${endDate}`
      if (startDate) return startDate
      if (endDate) return `to ${endDate}`
      return '-'
    })
  }

  return ['-']
}

const getSampleDateSortTimestamp = (item) => {
  const sampleDates = normalizeSampleValues(item?.sampleDate)
    .map(value => getTimestamp(value))
    .filter(value => value > 0)

  const periodDates = normalizeSamplePeriodRanges(item?.samplePeriods)
    .flatMap(({ start, end }) => [getTimestamp(start), getTimestamp(end)])
    .filter(value => value > 0)

  const candidates = [...sampleDates, ...periodDates]
  return candidates.length > 0 ? Math.min(...candidates) : 0
}

/**
 * Format authors - handles array of author objects, strings, and null values
 */
const formatAuthors = (rawAuthors) => {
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

    if (formatted.length > 3) {
      return formatted.slice(0, 3).join(', ')+"..."
    }
    else{
      return formatted.length > 0 ? formatted.join(', ') : '-'
    }

  }

  if (typeof rawAuthors === 'string') return rawAuthors || '-'

  return '-'
}

/**
 * Format institution - handles arrays and strings
 */
const normalizeInstitutionIds = (institution) => {
  if (Array.isArray(institution)) {
    return institution
      .map(inst => institutionStore.getName(inst, false)[0])
  }
  const singleId = String(institution || '').trim()
  return singleId ? [singleId] : []
}

const formatInstitution = (institution) => {
  const ids = normalizeInstitutionIds(institution)
  if (ids.length === 0) return '-'
  return ids.map(id => institutionStore.getName(id)).join(' ')
}

/**
 * Format category - handles arrays, strings, and null values
 */
const formatCategory = (category) => {
  if (!category) return '-'
  if (Array.isArray(category)) {
    const validCategories = category
      .map(cat => (typeof cat === 'string' ? cat.trim() : ''))
      .filter(Boolean)
    return validCategories.length > 0 ? validCategories.join(', ') : '-'
  }
  if (typeof category === 'string') return category.trim() || '-'
  return '-'
}

/**
 * Truncate text to specified length
 */
const truncateText = (text, length) => {
  if (!text) return ''
  if (text.length <= length) return text
  return text.substring(0, length) + '...'
}
</script>

<style scoped>
.metadata-help-dialog :deep(.v-card) {
  max-height: 90vh;
  display: flex;
  flex-direction: column;
}

.metadata-help-dialog :deep(.v-card-text) {
  overflow-y: auto;
  flex: 1;
}

.table-container {
  overflow-x: auto;
}

.table-container :deep(.v-data-table) {
  font-size: 0.85rem;
}

.table-container :deep(.v-data-table td) {
  padding: 8px !important;
}

.table-container :deep(.v-data-table tbody tr) {
  cursor: pointer;
  transition: background-color 0.2s ease;
}

.table-container :deep(.v-data-table tbody tr:hover) {
  background-color: rgba(25, 118, 210, 0.04);
}

a {
  color: inherit;
  text-decoration: none;
  pointer-events: auto;
}

a:hover {
  text-decoration: underline;
}

.file-dropzone {
  border: 2px dashed rgba(25, 118, 210, 0.35);
  border-radius: 10px;
  padding: 1.25rem;
  text-align: center;
  cursor: pointer;
  background: rgba(25, 118, 210, 0.04);
  transition: border-color 0.2s ease, background-color 0.2s ease;
}
.file-dropzone:hover,
.file-dropzone:focus-visible,
.file-dropzone--active {
  border-color: rgb(var(--v-theme-primary));
  background: rgba(25, 118, 210, 0.1);
}
</style>
