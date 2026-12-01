/**
 * Shared functions for dataset forms (AddDataset and ModifyDataset)
 * This composable contains all functions that are used by both views
 */


import { computed, toRaw } from 'vue'
import { useSnackbarStore } from '../stores/snackbar'
import { useAuthStore } from '../stores/authStore'
import api from '../client/api'
import { useRoute } from 'vue-router'
import { normalizeCitationDoiList, normalizeTemplateMetadata, getInvalidCitationDoiEntries } from '../utils/metadataTemplate'

export function useDatasetFormFunctions() {
  const snackbar = useSnackbarStore()
  const route = useRoute()
  const delay = (ms) => new Promise((res) => setTimeout(res, ms))
  const hasScientificDomainValue = (domain) => {
    if (domain === null || domain === undefined) return false
    if (typeof domain === 'number') return true
    if (typeof domain === 'string') return domain.trim().length > 0
    if (typeof domain === 'object') {
      if (domain.id !== null && domain.id !== undefined && domain.id !== '') return true
      return String(domain.name || domain.label || '').trim().length > 0
    }
    return false
  }

  const toComparablePublisher = (publisher) => {
    if (publisher === null || publisher === undefined) return ''
    if (typeof publisher === 'object') {
      const id = publisher.id ?? publisher.value ?? null
      if (id !== null && id !== undefined && String(id).trim() !== '') return String(id).trim()
      const label = publisher.label ?? publisher.name ?? ''
      return String(label).trim().toLowerCase()
    }
    return String(publisher).trim()
  }

  const toComparableSampleDate = (sampleDate) => {
    if (sampleDate === null || sampleDate === undefined) return ''
    if (Array.isArray(sampleDate)) {
      return sampleDate.map(d => String(d).trim()).filter(d => d !== '').sort().join('|')
    }
    return String(sampleDate).trim()
  }

  const dedupeScientificDomains = (domains = []) => {
    const seen = new Set()
    const unique = []
    for (const domain of Array.isArray(domains) ? domains : []) {
      if (!hasScientificDomainValue(domain)) continue
      let key = null
      if (typeof domain === 'number') key = `id:${domain}`
      else if (typeof domain === 'string') key = `name:${domain.trim().toLowerCase()}`
      else if (typeof domain === 'object') {
        if (domain.id !== null && domain.id !== undefined && domain.id !== '') {
          key = `id:${domain.id}`
        } else {
          key = `name:${String(domain.name || domain.label || '').trim().toLowerCase()}`
        }
      }
      if (!key || seen.has(key)) continue
      seen.add(key)
      unique.push(domain)
    }
    return unique
  }

  const normalizeScientificDomainIds = (domains = []) => {
    const normalized = []
    const seen = new Set()

    for (const domain of Array.isArray(domains) ? domains : []) {
      let id = null

      if (typeof domain === 'number' && Number.isFinite(domain)) {
        id = domain
      } else if (typeof domain === 'string') {
        const trimmed = domain.trim()
        if (/^\d+$/.test(trimmed)) id = Number(trimmed)
      } else if (domain && typeof domain === 'object') {
        const rawId = domain.id ?? domain.value ?? null
        if (typeof rawId === 'number' && Number.isFinite(rawId)) {
          id = rawId
        } else if (typeof rawId === 'string' && /^\d+$/.test(rawId.trim())) {
          id = Number(rawId.trim())
        }
      }

      if (!Number.isFinite(id)) continue
      if (seen.has(id)) continue
      seen.add(id)
      normalized.push(id)
    }

    return normalized
  }

  // Helpers to detect File/Blob-like objects. Vue's reactivity may wrap
  // File/Blob instances in proxies which can break instanceof checks,
  // so use duck-typing fallbacks.
  const unwrap = (v) => {
    try { return toRaw(v) } catch (e) { return v }
  }

  const isBlobLike = (b) => {
    const raw = unwrap(b)
    if (!raw) return false
    try {
      if (raw instanceof Blob) return true
    } catch (e) { /* proxy may throw */ }
    return (typeof raw.size === 'number' && typeof raw.type === 'string' && (typeof raw.slice === 'function' || typeof raw.arrayBuffer === 'function'))
  }

  const isFileLike = (f) => {
    const raw = unwrap(f)
    if (!raw) return false
    try {
      if (raw instanceof File) return true
    } catch (e) { /* proxy may throw */ }
    return (typeof raw.name === 'string' && typeof raw.size === 'number' && (typeof raw.slice === 'function' || typeof raw.arrayBuffer === 'function'))
  }

  const fileIdentityKey = (file) => {
    if (!file || typeof file !== 'object') return ''
    const name = String(file.name || file.original || '')
    const size = Number.isFinite(Number(file.size)) ? String(Number(file.size)) : ''
    const lastModified = Number.isFinite(Number(file.lastModified)) ? String(Number(file.lastModified)) : ''
    const saved = String(file.saved || '')
    const url = String(file.url || file.download_url || file.path || '')
    return `${name}::${size}::${lastModified}::${saved}::${url}`
  }
  
  /**
   * Pushes a { name, url, saved } entry into formData.datasetFileOld,
   * de-duplicating against existing non-deleted entries.
   */
  const pushToOldFiles = (formData, entry) => {
    if (!Array.isArray(formData.datasetFileOld)) formData.datasetFileOld = []
    const alreadyExists = formData.datasetFileOld.some((existing) => (
      !existing?._deleted
      && (existing?.name || '') === (entry.name || '')
      && (existing?.url || '') === (entry.url || '')
      && (existing?.saved || '') === (entry.saved || '')
    ))
    if (!alreadyExists) {
      formData.datasetFileOld.push({ ...entry, _deleted: false })
    }
  }
  
  /**
   * Removes a specific file object (by reference) from a "new files" array.
   * Reference equality is intentional and safe here: we're only ever removing
   * objects we ourselves pushed into `uploadedFileRefs` moments earlier in the
   * same function call, so there's no risk of misidentifying a different file
   * that happens to share a name/size.
   */
  const removeByReference = (list, file) => {
    if (!Array.isArray(list)) return
    const idx = list.indexOf(file)
    if (idx !== -1) list.splice(idx, 1)
  }
  
  /**
   * Moves every file object flagged `_autosavedUploaded` out of
   * `_confirmedFiles` / `datasetFile` and into `datasetFileOld`.
   *
   * Call this at the very top of autoSaveDraft / saveDraft / submitDataset,
   * before reading `_confirmedFiles` / `datasetFile`, so a file that was
   * persisted on a previous save never lingers in the "new files" lists.
   */
  const relocateAlreadyPersistedFiles = (formData) => {
    const relocateFrom = (list) => {
      if (!Array.isArray(list)) return
      for (let i = list.length - 1; i >= 0; i--) {
        const file = list[i]
        if (!file || typeof file !== 'object') continue
        if (file._autosavedUploaded) {
          pushToOldFiles(formData, { name: file.name, url: file.url || null, saved: file.saved || null })
          list.splice(i, 1)
        }
      }
    }
    relocateFrom(formData._confirmedFiles)
    relocateFrom(formData.datasetFile)
  }
  
  /**
   * Called once a save request has succeeded. `uploadedFileRefs` is the exact
   * list of file objects that were appended as new uploads in that request
   * (collected while building the FormData, not derived from any response).
   * Moves each of them into datasetFileOld so the next save recognizes them
   * as already-persisted instead of re-uploading.
   */
  const markUploadedFilesAsPersisted = (formData, uploadedFileRefs) => {
    if (!formData || !Array.isArray(uploadedFileRefs) || uploadedFileRefs.length === 0) return
  
    uploadedFileRefs.forEach((file) => {
      if (!file || typeof file !== 'object') return
      pushToOldFiles(formData, { name: file.name, url: file.url || null, saved: file.saved || null })
      removeByReference(formData._confirmedFiles, file)
      removeByReference(formData.datasetFile, file)
    })
  }

  /**
   * Create array manipulation functions for formData
   */
  const createArrayHelpers = (formData) => {
    return {
      addAuthor: () => {
        formData.value.authors.push({
          firstname: '',
          lastname: '',
          email: '',
          orcid: ''
        })
      },
      
      removeAuthor: (index) => {
        if (formData.value.authors.length > 1) {
          formData.value.authors.splice(index, 1)
        }
      },
      
      addMeasurement: () => {
        formData.value.measurements.push({
          nature: '',
          abbreviation: '',
          unit: ''
        })
      },
      
      removeMeasurement: (index) => {
        formData.value.measurements.splice(index, 1)
      },
      
      addScientificDomain: () => {
        formData.value.scientificDomains.push(null)
      },
      
      removeScientificDomain: (index) => {
        if (formData.value.scientificDomains.length > 1) {
          formData.value.scientificDomains.splice(index, 1)
        }
      },

      addKeyword: () => {
        formData.value.keywords.push('')
      },
      
      removeKeyword: (index) => {
        if (formData.value.keywords.length > 1) {
          formData.value.keywords.splice(index, 1)
        }
      },

      addCitationDoi: () => {
        formData.value.citationDoi.push({ doi: '', author: '', title: '' })
      },

      removeCitationDoi: (index) => {
        if (formData.value.citationDoi.length > 1) {
          formData.value.citationDoi.splice(index, 1)
        }
      },
      
      addFunding: () => {
        formData.value.fundings.push('')
      },
      
      removeFunding: (index) => {
        if (formData.value.fundings.length > 1) {
          formData.value.fundings.splice(index, 1)
        }
      },
      
      addSamplingPoint: () => {
        formData.value.samplingPoints.push({
          name: '',
          coordinateSystem: 'WGS84 Greenwich',
          abbreviation: '',
          longitude: '',
          latitude: '',
          elevation: '',
          description: ''
        })
      },
      
      removeSamplingPoint: (index) => {
        if (formData.value.samplingPoints.length > 1) {
          formData.value.samplingPoints.splice(index, 1)
        }
      },
      
      addAdditionalField: () => {
        formData.value.additionalFields.push({ name: '', value: '' })
      },
      
      removeAdditionalField: (index) => {
        formData.value.additionalFields.splice(index, 1)
      },
      
      addMethodologyKeyword: () => {
        formData.value.methodologyKeywords.push({
          keyword: '',
          description: ''
        })
      },
      
      removeMethodologyKeyword: (index) => {
        formData.value.methodologyKeywords.splice(index, 1)
      },
      
      addMethodologyAcronym: () => {
        formData.value.methodologyAcronyms.push({
          acronym: '',
          description: ''
        })
      },
      
      removeMethodologyAcronym: (index) => {
        formData.value.methodologyAcronyms.splice(index, 1)
      },

      addSampleType: () => {
        if (!Array.isArray(formData.value.sampleType)) {
          if (typeof formData.value.sampleType === 'string' && formData.value.sampleType.trim() !== '') {
            formData.value.sampleType = [formData.value.sampleType]
          } else {
            formData.value.sampleType = []
          }
        }
        formData.value.sampleType.push('')
      },
      removeSampleType: (index) => {
        if (!Array.isArray(formData.value.sampleType)) {
          if (typeof formData.value.sampleType === 'string' && formData.value.sampleType.trim() !== '') {
            formData.value.sampleType = [formData.value.sampleType]
          } else {
            formData.value.sampleType = []
          }
        }
        if (formData.value.sampleType.length > 1) {
          formData.value.sampleType.splice(index, 1)
        }
      },
    }
  }

  /**
   * Create computed properties for validating formData arrays
   */
  const createValidationComputed = (formData) => {
    return {
      validScientificDomains: computed(() => {
        return formData.value.scientificDomains?.filter(hasScientificDomainValue) || []
      }),
      
      validMeasurements: computed(() => {
        return formData.value.measurements?.filter(m => 
          m?.nature?.trim() || m?.abbreviation?.trim() || m?.unit?.trim()
        ) || []
      }),
      
      validMethodologyKeywords: computed(() => {
        return formData.value.methodologyKeywords?.filter(k => 
          k?.keyword?.trim() && k?.description?.trim()
        ) || []
      }),
      
      validMethodologyAcronyms: computed(() => {
        return formData.value.methodologyAcronyms?.filter(a => 
          a?.acronym?.trim() || a?.description?.trim()
        ) || []
      }),
      
      validSamplingPoints: computed(() => {
        return formData.value.samplingPoints?.filter(sp => {
          if (!sp) return false
          const hasRealData = sp.name?.trim() || sp.abbreviation?.trim() ||
            sp.longitude?.toString().trim() || sp.latitude?.toString().trim() ||
            sp.elevation?.toString().trim() || sp.description?.trim()
          if (hasRealData) return true
          // coordinateSystem defaults to 'WGS84 Greenwich' on every new/empty
          // sampling point row, so it being non-empty doesn't by itself mean the
          // user filled anything in. Only count it as real data if it was
          // actually changed away from that default.
          if (sp.coordinateSystem?.trim() && sp.coordinateSystem !== 'WGS84 Greenwich') return true
          return false
        }) || []
      })
    }
  }

  /**
   * Create initial form data structure
   */
  const createInitialFormData = () => ({
    title: '',
    subtitle: '',
    project: '',
    language: '',
    authors: [
      {
        firstname: '',
        lastname: '',
        email: '',
        orcid: '',
        institution: '',
      }
    ],
    contributors: [],
    description: '',
    publisher: '',
    scientificDomains: [null],
    measurements: [
      {
        nature: '',
        abbreviation: '',
        unit: ''
      }
    ],
    noMeasurement: true,
    sampleType: [''],
    sampleDateType: 'date',
    sampleDate: [''],
    samplePeriods: [{ start: '', end: '' }],
        addSampleDate: () => {
          if (!Array.isArray(formData.value.sampleDate)) formData.value.sampleDate = []
          formData.value.sampleDate.push('')
        },
        removeSampleDate: (idx) => {
          if (Array.isArray(formData.value.sampleDate) && formData.value.sampleDate.length > 1) {
            formData.value.sampleDate.splice(idx, 1)
          }
        },
        addSamplePeriod: () => {
          if (!Array.isArray(formData.value.samplePeriods)) formData.value.samplePeriods = []
          formData.value.samplePeriods.push({ start: '', end: '' })
        },
        removeSamplePeriod: (idx) => {
          if (Array.isArray(formData.value.samplePeriods) && formData.value.samplePeriods.length > 1) {
            formData.value.samplePeriods.splice(idx, 1)
          }
        },
    samplingPoints: [
      {
        name: '',
        coordinateSystem: 'WGS84 Greenwich',
        abbreviation: '',
        longitude: '',
        latitude: '',
        elevation: '',
        description: ''
      }
    ],
    license: '',
    accessType: '',
    embargoDate: '',
    datasetFile: [],
    keywords: [''],
    earthPortalKeywords: [],
    fundings: [''],
    methodologyKeywords: [
      { keyword: '', description: '' },
      { keyword: 'sampling method', description: '' },
      { keyword: 'conditioning', description: '' },
      { keyword: 'analysis methods', description: '' },
      { keyword: 'field campaign report', description: '' },
      { keyword: 'sample storage', description: '' },
      { keyword: 'comment', description: '' }
    ],
    methodologyAcronyms: [],
    citationDoi: [{ doi: '', author: '', title: '' }],
    igsn: '',
    swhid: '',
    RAiD: '',
    pidinst: '',
    grantid: '',
    additionalFields: []
  })

  /**
   * Get all missing required fields for validation
   */
  const getMissingRequiredFields = (formData) => {
    const missing = []
    const hasRequiredValue = (value) => {
      if (value === null || value === undefined) return false
      if (typeof value === 'string') return value.trim() !== ''
      if (Array.isArray(value)) return value.some(hasRequiredValue)
      if (typeof value === 'object') {
        const identityKeys = ['id', 'value', 'label', 'name'].filter((key) => key in value)
        const values = identityKeys.length > 0 ? identityKeys.map((key) => value[key]) : Object.values(value)
        return values.some(hasRequiredValue)
      }
      return !!value
    }
    const data = formData || {}
    
    // Check general information
    if (!hasRequiredValue(data.title)) missing.push('Title')
    if (!hasRequiredValue(data.language)) missing.push('Language')
    if (!hasRequiredValue(data.description)) missing.push('Description')
    
    // Check scientific domains
    const validScientificDomains = data.scientificDomains?.filter(hasScientificDomainValue)
    if (!validScientificDomains || validScientificDomains.length === 0) {
      missing.push('At least one Scientific Domain')
    }
    
    // Check Institutional information
    if (!hasRequiredValue(data.publisher)) missing.push('Publisher/Editor')
    
    // Check authors
    ;(Array.isArray(data.authors) ? data.authors : []).forEach((author, idx) => {
      if (!hasRequiredValue(author?.firstname)) missing.push(`Author ${idx + 1} First Name`)
      if (!hasRequiredValue(author?.lastname)) missing.push(`Author ${idx + 1} Last Name`)
      if (!hasRequiredValue(author?.email)) missing.push(`Author ${idx + 1} Email`)
      if (!hasRequiredValue(author?.institution)) missing.push(`Author ${idx + 1} Institution`)
    })
    
    // Check license and access
    if (!hasRequiredValue(data.license)) missing.push('License')
    if (!hasRequiredValue(data.accessType)) missing.push('Access Type')
    if (data.accessType === 'Embargo' && !hasRequiredValue(data.embargoDate)) {
      missing.push('Embargo Until')
    }
    
    // Check dataset file (must be present in either new or old list, excluding deleted)
    const hasOldFiles = Array.isArray(data.datasetFileOld) && data.datasetFileOld.filter(f => !f._deleted).length > 0;
    const hasNewFiles = (Array.isArray(data._confirmedFiles) && data._confirmedFiles.length > 0) || (Array.isArray(data.datasetFile) && data.datasetFile.length > 0);
    if (!hasOldFiles && !hasNewFiles) {
      missing.push('Dataset File');
    }
    
    return missing
  }


  /**
   * Display help information for the "Automatically Load Metadata" feature
   */
  const showAutoload = (conceptToExplain, showConceptHelp) => {
    conceptToExplain.value = {
      label: 'Automatically load Metadata',
      explanation: 'This button takes all the already filled fields and finds the closest match in the uploaded dataset. This way you will be able to choose a dataset and the metadata will automatically be fielded. You will be able to choose between the field you already filled and the new metadata field value.',
      tips: 'Please verify the metadata and complete the missing information before submitting.'
    }
    showConceptHelp.value = true
  }

  /**
   * Check for conflicts between form data and dataset
   * Returns array of conflicts that need user confirmation
   */
  const checkConflicts = (dataset, formData, options = {}) => {
    const conflicts = []

    // Extract metadata if available
    const metadata = dataset.metadata || {}
    const display = options.display || {}

    const isEmptyValue = (value) => {
      if (value === null || value === undefined) return true
      if (typeof value === 'string') return value.trim() === ''
      if (Array.isArray(value)) return value.length === 0
      if (typeof value === 'object') return Object.keys(value).length === 0
      return false
    }

    const normalizeAuthor = (author) => {
      if (!author || typeof author !== 'object') return null
      return {
        firstname: author.firstname || '',
        lastname: author.lastname || '',
        email: author.email || '',
        orcid: author.orcid || '',
        institution: author.institution || ''
      }
    }

    const normalizeList = (value) => {
      if (Array.isArray(value)) return value
      if (isEmptyValue(value)) return []
      return [value]
    }

    const normalizeByKey = (key, value) => {
      if (key === 'scientificDomains') {
        return dedupeScientificDomains(normalizeList(value))
      }
      if (key === 'citationDoi') {
        return normalizeCitationDoiList(value, { keepEmpty: false })
      }
      if (key === 'authors' || key === 'contributors') {
        return normalizeList(value).map(normalizeAuthor).filter(Boolean)
      }
      if (['keywords', 'fundings', 'methodologyKeywords', 'methodologyAcronyms', 'measurements', 'samplingPoints', 'additionalFields'].includes(key)) {
        return normalizeList(value)
      }
      if (typeof value === 'object' && value !== null) return JSON.parse(JSON.stringify(value))
      return value
    }

    const defaultDisplayValue = (value, key) => {
      if (isEmptyValue(value)) return '(empty)'
      if (Array.isArray(value)) {
        return value.map((item) => {
          if (item === null || item === undefined) return ''
          if (typeof item === 'string' || typeof item === 'number' || typeof item === 'boolean') return String(item)
          if (key === 'methodologyKeywords') return `${item.keyword || ''}${item.description ? `: ${item.description}` : ''}`.trim()
          if (key === 'methodologyAcronyms') return `${item.acronym || ''}${item.description ? `: ${item.description}` : ''}`.trim()
          if (key === 'measurements') return [item.nature, item.abbreviation, item.unit].filter(Boolean).join(' | ')
          if (key === 'samplingPoints') return [item.name, item.coordinateSystem, item.longitude, item.latitude].filter(Boolean).join(' | ')
          if (key === 'additionalFields') return `${item.name || ''}${item.value ? `: ${item.value}` : ''}`.trim()
          if (key === 'authors' || key === 'contributors') return [item.firstname, item.lastname, item.email, item.orcid, item.institution].filter(Boolean).join(' | ')
          return JSON.stringify(item)
        }).filter(Boolean).join(', ')
      }
      if (typeof value === 'object') return JSON.stringify(value)
      return String(value)
    }

    const formatDisplay = (key, value, side) => {
      const formatter = side === 'current' ? display.current?.[key] : display.new?.[key]
      if (typeof formatter === 'function') {
        const formatted = formatter(value)
        return defaultDisplayValue(formatted, key)
      }
      return defaultDisplayValue(value, key)
    }

    const addConflict = (key, label, currentValue, newValue) => {
      const normalizedCurrent = normalizeByKey(key, currentValue)
      const normalizedNew = normalizeByKey(key, newValue)

      const currentEmpty = isEmptyValue(normalizedCurrent)
      const newEmpty = isEmptyValue(normalizedNew)
      if (currentEmpty || newEmpty) return

      if (JSON.stringify(normalizedCurrent) === JSON.stringify(normalizedNew)) return

      conflicts.push({
        key,
        label,
        current: formatDisplay(key, normalizedCurrent, 'current'),
        new: formatDisplay(key, normalizedNew, 'new')
      })
    }

    const sourceTitle = metadata.title || dataset.title || dataset.dataset_name || ''
    const sourceSubtitle = metadata.subtitle || dataset.subtitle || ''
    const sourceProject = metadata.project || dataset.project || ''
    const sourceDescription = metadata.description || dataset.description || ''
    const sourceLanguage = metadata.language || dataset.language || ''
    const sourcePublisher = metadata.publisher || dataset.publisher || ''
    const sourceSampleType = metadata.sampleType || dataset.sampleType || ''
    const sourceSampleDate = metadata.sampleDate || dataset.sampleDate || ''
    const sourceLicense = metadata.license || dataset.license || ''
    const sourceAccessType = metadata.accessType || dataset.accessType || ''
    const sourceEmbargoDate = metadata.embargoDate || dataset.embargoDate || ''
    const sourceCitationDoi = metadata.citationDoi || metadata.citationdoi || dataset.citationDoi || dataset.citationdoi || ''
    const sourceCategories = dataset.categories ?? metadata.category
    const sourceScientificDomains = Array.isArray(sourceCategories) ? sourceCategories : normalizeList(sourceCategories)
    const sourceFundings = metadata.fundings ?? dataset.fundings
    const sourceKeywords = metadata.keywords ?? dataset.keywords
    const sourceMethodologyKeywords = metadata.methodologyKeywords ?? dataset.methodologyKeywords
    const sourceMethodologyAcronyms = metadata.methodologyAcronyms ?? dataset.methodologyAcronyms
    const sourceMeasurements = metadata.measurements ?? dataset.measurements
    const sourceSamplingPoints = metadata.samplingPoints ?? dataset.samplingPoints
    const sourceAdditionalFields = metadata.additionalFields ?? dataset.additionalFields
    const sourceAuthors = metadata.authors || dataset.authors || []
    const sourceContributors = metadata.contributors || dataset.contributors || []

    addConflict('title', 'Title', formData.value.title, sourceTitle)
    addConflict('subtitle', 'Subtitle', formData.value.subtitle, sourceSubtitle)
    addConflict('project', 'Project', formData.value.project, sourceProject)
    addConflict('description', 'Description', formData.value.description, sourceDescription)
    addConflict('language', 'Language', formData.value.language, sourceLanguage)
    addConflict('publisher', 'Publisher/Editor', formData.value.publisher, sourcePublisher)
    addConflict('sampleType', 'Sample Type', formData.value.sampleType, sourceSampleType)
    addConflict('sampleDate', 'Sample Date', formData.value.sampleDate, sourceSampleDate)
    const sourceSamplePeriods = metadata.samplePeriods || dataset.samplePeriods
    addConflict('samplePeriods', 'Sample Periods', formData.value.samplePeriods, sourceSamplePeriods)
    // Dates and periods are mutually exclusive: importing one kind over the other is a conflict
    {
      const periodFilled = (list) => (Array.isArray(list) ? list : [list]).some(p => p && typeof p === 'object' && (p.start || p.end))
      const dateFilled = (list) => (Array.isArray(list) ? list : [list]).some(d => typeof d === 'string' && d.trim())
      const currentDates = dateFilled(formData.value.sampleDate)
      const currentPeriods = periodFilled(formData.value.samplePeriods)
      const sourceDates = dateFilled(sourceSampleDate)
      const sourcePeriods = periodFilled(sourceSamplePeriods)
      const fmtDates = (l) => (Array.isArray(l) ? l : [l]).filter(d => typeof d === 'string' && d).join(', ')
      const fmtPeriods = (l) => (Array.isArray(l) ? l : [l]).filter(p => p && (p.start || p.end)).map(p => `${p.start || '?'} - ${p.end || '?'}`).join(', ')
      if (currentDates && !currentPeriods && sourcePeriods && !sourceDates) {
        conflicts.push({ key: 'samplePeriods', label: 'Sampling dates', current: `Dates: ${fmtDates(formData.value.sampleDate)}`, new: `Periods: ${fmtPeriods(sourceSamplePeriods)}` })
      } else if (currentPeriods && !currentDates && sourceDates && !sourcePeriods) {
        conflicts.push({ key: 'sampleDate', label: 'Sampling dates', current: `Periods: ${fmtPeriods(formData.value.samplePeriods)}`, new: `Dates: ${fmtDates(sourceSampleDate)}` })
      }
    }
    addConflict('license', 'License', formData.value.license, sourceLicense)
    addConflict('accessType', 'Access Type', formData.value.accessType, sourceAccessType)
    addConflict('embargoDate', 'Embargo Date', formData.value.embargoDate, sourceEmbargoDate)
    addConflict('citationDoi', 'Citation DOI', formData.value.citationDoi, sourceCitationDoi)
    addConflict('igsn', 'IGSN', formData.value.igsn, metadata.igsn)
    addConflict('swhid', 'SWHID', formData.value.swhid, metadata.swhid)
    addConflict('RAiD', 'RAiD', formData.value.RAiD, metadata.RAiD)
    addConflict('pidinst', 'PIDInst', formData.value.pidinst, metadata.pidinst)
    addConflict('grantid', 'GrantId', formData.value.grantid, metadata.grantid)
    addConflict('keywords', 'Keywords', formData.value.keywords, sourceKeywords)
    addConflict('fundings', 'Fundings', formData.value.fundings, sourceFundings)
    addConflict('scientificDomains', 'Scientific Domains', formData.value.scientificDomains, sourceScientificDomains)
    addConflict('methodologyKeywords', 'Methodology Keywords', formData.value.methodologyKeywords, sourceMethodologyKeywords)
    addConflict('methodologyAcronyms', 'Methodology Acronyms', formData.value.methodologyAcronyms, sourceMethodologyAcronyms)
    addConflict('measurements', 'Measurements', formData.value.measurements, sourceMeasurements)
    addConflict('samplingPoints', 'Sampling Points', formData.value.samplingPoints, sourceSamplingPoints)
    addConflict('additionalFields', 'Additional Fields', formData.value.additionalFields, sourceAdditionalFields)
    addConflict('authors', 'Authors', formData.value.authors, sourceAuthors)
    addConflict('contributors', 'Contributors', formData.value.contributors, sourceContributors)

    return conflicts
  }

  /**
   * Handle merge confirmation from dialog
   */
  const handleMergeConfirm = (choices, formData, pendingDataset, onClose) => {
    try {
      const pending = pendingDataset.value || {}
      const metadata = pending.metadata || {}
      const shouldMergeFullMeta = !!pending.__mergeFullMeta

      const keepKeys = new Set(
        Object.entries(choices || {})
          .filter(([, choice]) => choice === 'keep')
          .map(([key]) => key)
      )

      const mergeMetadata = { ...metadata }
      const mergeDatasetInput = { ...pending, metadata: mergeMetadata }

      const clearMergeSourceForKey = (key) => {
        switch (key) {
          case 'title':
            delete mergeMetadata.title
            delete mergeDatasetInput.title
            delete mergeDatasetInput.dataset_name
            break
          case 'subtitle':
            delete mergeMetadata.subtitle
            delete mergeDatasetInput.subtitle
            break
          case 'project':
            delete mergeMetadata.project
            delete mergeDatasetInput.project
            break
          case 'description':
            delete mergeMetadata.description
            delete mergeDatasetInput.description
            break
          case 'language':
            delete mergeMetadata.language
            delete mergeDatasetInput.language
            break
          case 'publisher':
            delete mergeMetadata.publisher
            delete mergeDatasetInput.publisher
            break
          case 'sampleType':
            delete mergeMetadata.sampleType
            delete mergeDatasetInput.sampleType
            break
          case 'sampleDate':
            delete mergeMetadata.sampleDate
            delete mergeDatasetInput.sampleDate
            break
          case 'samplePeriods':
            delete mergeMetadata.samplePeriods
            delete mergeDatasetInput.samplePeriods
            break
          case 'samplePeriodStart':
            delete mergeMetadata.samplePeriodStart
            delete mergeDatasetInput.samplePeriodStart
            break
          case 'samplePeriodEnd':
            delete mergeMetadata.samplePeriodEnd
            delete mergeDatasetInput.samplePeriodEnd
            break
          case 'license':
            delete mergeMetadata.license
            delete mergeDatasetInput.license
            break
          case 'accessType':
            delete mergeMetadata.accessType
            delete mergeDatasetInput.accessType
            break
          case 'embargoDate':
            delete mergeMetadata.embargoDate
            delete mergeDatasetInput.embargoDate
            break
          case 'keywords':
            delete mergeMetadata.keywords
            delete mergeDatasetInput.keywords
            break
          case 'fundings':
            delete mergeMetadata.fundings
            delete mergeDatasetInput.fundings
            break
          case 'scientificDomains':
            delete mergeMetadata.category
            delete mergeDatasetInput.categories
            break
          case 'methodologyKeywords':
            delete mergeMetadata.methodologyKeywords
            delete mergeDatasetInput.methodologyKeywords
            break
          case 'methodologyAcronyms':
            delete mergeMetadata.methodologyAcronyms
            delete mergeDatasetInput.methodologyAcronyms
            break
          case 'measurements':
            delete mergeMetadata.measurements
            delete mergeDatasetInput.measurements
            break
          case 'samplingPoints':
            delete mergeMetadata.samplingPoints
            delete mergeDatasetInput.samplingPoints
            break
          case 'additionalFields':
            delete mergeMetadata.additionalFields
            delete mergeDatasetInput.additionalFields
            break
          case 'citationDoi':
            delete mergeMetadata.citationDoi
            delete mergeMetadata.citationdoi
            delete mergeDatasetInput.citationDoi
            delete mergeDatasetInput.citationdoi
            break
          case 'igsn':
            delete mergeMetadata.igsn
            delete mergeDatasetInput.igsn
            break
          case 'swhid':
            delete mergeMetadata.swhid
            delete mergeDatasetInput.swhid
            break
          case 'RAiD':
            delete mergeMetadata.RAiD
            delete mergeDatasetInput.RAiD
            break
          case 'pidinst':
            delete mergeMetadata.pidinst
            delete mergeDatasetInput.pidinst
            break
          case 'grantid':
            delete mergeMetadata.grantid
            delete mergeDatasetInput.grantid
            break
          case 'authors':
            delete mergeMetadata.authors
            delete mergeDatasetInput.authors
            break
          case 'contributors':
            delete mergeMetadata.contributors
            delete mergeDatasetInput.contributors
            break
          default:
            break
        }
      }

      keepKeys.forEach(clearMergeSourceForKey)

      // Apply user choices for conflicting fields
      if (choices.title === 'replace' && metadata.title) {
        formData.value.title = metadata.title
      }
      if (choices.subtitle === 'replace' && metadata.subtitle) {
        formData.value.subtitle = metadata.subtitle
      }
      if (choices.project === 'replace' && metadata.project) {
        formData.value.project = metadata.project
      }
      if (choices.description === 'replace' && metadata.description) {
        formData.value.description = metadata.description
      }
      if (choices.language === 'replace' && metadata.language) {
        formData.value.language = metadata.language
      }
      if (choices.publisher === 'replace' && metadata.publisher) {
        formData.value.publisher = metadata.publisher
      }
      if (choices.sampleType === 'replace' && (metadata.sampleType || pendingDataset.value?.sampleType)) {
        const replaced = metadata.sampleType || pendingDataset.value?.sampleType
      formData.value.sampleType = Array.isArray(replaced) ? replaced : [replaced]
      }
      if (choices.sampleDate === 'replace' && (metadata.sampleDate || pendingDataset.value?.sampleDate)) {
        const arr = Array.isArray(metadata.sampleDate) ? metadata.sampleDate : [metadata.sampleDate]
        formData.value.sampleDate = arr.filter(d => typeof d === 'string' && d)
        if (formData.value.sampleDate.length) {
          formData.value.sampleDateType = 'date'
          formData.value.samplePeriods = [{ start: '', end: '' }]
        }
      }
      if (choices.samplePeriods === 'replace' && (metadata.samplePeriods || pendingDataset.value?.samplePeriods)) {
        const arr = Array.isArray(metadata.samplePeriods) ? metadata.samplePeriods : [metadata.samplePeriods]
        formData.value.samplePeriods = arr.filter(p => p && typeof p === 'object' && 'start' in p && 'end' in p)
        if (formData.value.samplePeriods.length) {
          formData.value.sampleDateType = 'period'
          formData.value.sampleDate = ['']
        }
      }
      if (choices.license === 'replace' && metadata.license) {
        formData.value.license = metadata.license
      }
      if (choices.accessType === 'replace' && metadata.accessType) {
        formData.value.accessType = metadata.accessType
      }
      if (choices.embargoDate === 'replace' && metadata.embargoDate) {
        formData.value.embargoDate = metadata.embargoDate
      }
      if (choices.keywords === 'replace' && metadata.keywords) {
        formData.value.keywords = metadata.keywords
      }
      if (choices.fundings === 'replace') {
        if (metadata.fundings) {
          formData.value.fundings = metadata.fundings
        } else {
          console.warn('handleMergeConfirm: metadata.fundings is empty or undefined')
        }
      }
      if (choices.scientificDomains === 'replace' && metadata.category) {
        formData.value.scientificDomains = Array.isArray(metadata.category) ? metadata.category : [metadata.category]
      }
      if (choices.measurements === 'replace' && metadata.measurements) {
        formData.value.measurements = metadata.measurements
      }
      if (choices.samplingPoints === 'replace' && metadata.samplingPoints) {
        formData.value.samplingPoints = metadata.samplingPoints
      }
      if (choices.methodologyKeywords === 'replace' && metadata.methodologyKeywords) {
        formData.value.methodologyKeywords = metadata.methodologyKeywords
      }
      if (choices.methodologyAcronyms === 'replace' && metadata.methodologyAcronyms) {
        formData.value.methodologyAcronyms = metadata.methodologyAcronyms
      }
      const metadataCitationDoi = metadata.citationDoi || metadata.citationdoi
      if (choices.citationDoi === 'replace' && metadataCitationDoi) {
        formData.value.citationDoi = normalizeCitationDoiList(metadataCitationDoi)
      }
      if (choices.igsn === 'replace' && metadata.igsn) {
        formData.value.igsn = metadata.igsn
      }
      if (choices.swhid === 'replace' && metadata.swhid) {
        formData.value.swhid = metadata.swhid
      }
      if (choices.RAiD === 'replace' && metadata.RAiD) {
        formData.value.RAiD = metadata.RAiD
      }
      if (choices.pidinst === 'replace' && metadata.pidinst) {
        formData.value.pidinst = metadata.pidinst
      }
      if (choices.grantid === 'replace' && metadata.grantid) {
        formData.value.grantid = metadata.grantid
      }
      if (choices.contributors === 'replace') {
        formData.value.contributors = (metadata.contributors || pendingDataset.value?.contributors || []).map(person => ({ ...person }))
      }

      // Now merge non-conflicting data
      if (pendingDataset.value) {
        mergeDataset(mergeDatasetInput, formData, shouldMergeFullMeta)
      }

      // Close dialog and clear pending dataset
      if (onClose) {
        onClose()
      }
    } catch (error) {
      console.error('Error during merge:', error)
      snackbar.trigger({ message: 'Error merging dataset information', color: 'error', icon: 'mdi-close' })
    }
  }

  /**
   * Handle merge cancellation
   */
  const handleMergeCancel = (onClose) => {
    if (onClose) {
      onClose()
    }
  }

  // --- Shared FormData builders for draft / auto-save / submit ---

  const nonEmptyEntries = (list) => (Array.isArray(list) ? list : [list]).filter(
    (v) => v != null && (typeof v !== 'string' || v.trim() !== '')
  )

  const appendCommonFields = (fd, formData, { methodologyKeywords, methodologyAcronyms }) => {
    ;['title', 'subtitle', 'project', 'language', 'description', 'publisher', 'license', 'accessType', 'embargoDate',
      'igsn', 'swhid', 'RAiD', 'pidinst', 'grantid'].forEach((key) => {
      if (formData[key]) fd.append(key, formData[key])
    })
    const contributors = cleanAuthors(formData.contributors || []).filter(person =>
      person && Object.values(person).some(value => value && String(value).trim())
    )
    fd.append('contributors', JSON.stringify(contributors))

    const keywords = nonEmptyEntries(formData.keywords || []).map(keyword =>
      typeof keyword === 'string' ? keyword.trim() : keyword
    )
    if (keywords.length > 0) fd.append('keywords', JSON.stringify(keywords))
    const earthPortalKeywords = (formData.earthPortalKeywords || []).filter(keyword => keywords.includes(keyword))
    fd.append('earthPortalKeywords', JSON.stringify(earthPortalKeywords))
    const fundings = nonEmptyEntries(formData.fundings || [])
    if (fundings.length > 0) fd.append('fundings', JSON.stringify(fundings))

    if (methodologyKeywords.length > 0) fd.append('methodologyKeywords', JSON.stringify(methodologyKeywords))
    if (methodologyAcronyms.length > 0) fd.append('methodologyAcronyms', JSON.stringify(methodologyAcronyms))

    if (Array.isArray(formData.sampleType) && formData.sampleType.length > 0 && !(formData.sampleType.length === 1 && formData.sampleType[0] === '')) {
      fd.append('sampleType', JSON.stringify(formData.sampleType))
    }

    if ((formData.sampleDate || formData.samplePeriodStart || formData.samplePeriodEnd) && formData.sampleDateType) {
      fd.append('sampleDateType', formData.sampleDateType)
    }
    if (formData.sampleDateType === 'date' && Array.isArray(formData.sampleDate) && formData.sampleDate.some(d => typeof d === 'string' && d !== '')) {
      fd.append('sampleDate', JSON.stringify(formData.sampleDate))
    } else if (formData.sampleDateType === 'period' && Array.isArray(formData.samplePeriods) && formData.samplePeriods.some(p => p.start !== '' || p.end !== '')) {
      fd.append('samplePeriods', JSON.stringify(formData.samplePeriods))
    }

    const citationDoi = normalizeCitationDoiList(formData.citationDoi, { keepEmpty: false })
    if (citationDoi.length > 0) fd.append('citationDoi', JSON.stringify(citationDoi))
  }

  const appendMeasurementFields = (fd, formData, { measurements, samplingPoints }) => {
    if (measurements.length > 0) {
      fd.append('measurements', JSON.stringify(measurements))
      fd.append('noMeasurement', 'false')
    } else {
      fd.append('noMeasurement', 'true')
    }
    if (samplingPoints.length > 0) fd.append('samplingPoints', JSON.stringify(samplingPoints))
    if (formData.additionalFields?.length > 0) fd.append('additionalFields', JSON.stringify(formData.additionalFields))
  }

  // Institutions are sent as ids; drops UI-only keys.
  const cleanAuthors = (authors) => authors.map((author) => {
    if (!author) return author
    const cleaned = { ...author }
    const inst = author.institution
    if (inst && typeof inst === 'object') cleaned.institution = inst.id ?? inst.label ?? null
    delete cleaned._autocompleteKey
    return cleaned
  })

  const dedupeOldFiles = (entries) => {
    const seen = new Set()
    return entries.filter((entry) => {
      const key = `${entry.original || ''}::${entry.url || ''}::${entry.saved || ''}`
      if (seen.has(key)) return false
      seen.add(key)
      return true
    })
  }

  /**
   * Save dataset as draft
   */
  const saveDraft = async (formData, callbacks, isnew) => {
    const { setSubmitting, validMethodologyKeywords, validMethodologyAcronyms, validScientificDomains, validMeasurements, validSamplingPoints, navigateToDataset } = callbacks
  
    try {
      if (!formData.authors[0]?.email) {
        snackbar.trigger({
          message: 'Please provide your email in the first author so the draft can be found on your user page.',
          color: 'warning',
          icon: 'mdi-alert',
        })
        return
      }
  
      relocateAlreadyPersistedFiles(formData)
  
      setSubmitting(true)
  
      const formDataToSend = new FormData()
  
      appendCommonFields(formDataToSend, formData, { methodologyKeywords: validMethodologyKeywords.value, methodologyAcronyms: validMethodologyAcronyms.value })
  
      // --- Files ---
      let fileIdx = 0
      const oldFilesMeta = []
      const uploadedFileRefs = []
  
      if (formData.datasetFileOld && formData.datasetFileOld.length > 0) {
        for (const fileObj of formData.datasetFileOld.filter(f => !f._deleted)) {
          if (fileObj.file) {
            formDataToSend.append(`datasetFile[${fileIdx}]`, fileObj.file)
            fileIdx++
          } else if (isBlobLike(fileObj.blob)) {
            formDataToSend.append(`datasetFile[${fileIdx}]`, fileObj.blob, fileObj.name)
            fileIdx++
          } else if (fileObj.url) {
            oldFilesMeta.push({ original: fileObj.name, url: fileObj.url, saved: fileObj.saved || null })
          } else {
            oldFilesMeta.push({ original: fileObj.name, url: null, saved: fileObj.saved || null })
          }
        }
      }
  
      const confirmedFiles = (Array.isArray(formData._confirmedFiles) && formData._confirmedFiles.length > 0)
        ? formData._confirmedFiles
        : (Array.isArray(formData.datasetFile) && formData.datasetFile.length > 0 ? formData.datasetFile : [])
  
      const invalidFilesForDraft = []
      if (confirmedFiles && confirmedFiles.length > 0) {
        if (!formDataToSend._filePromises) formDataToSend._filePromises = []
        confirmedFiles.forEach((file, index) => {
          const idx = fileIdx + index
          if (file && isBlobLike(file.blob)) {
            formDataToSend.append(`datasetFile[${idx}]`, file.blob, file.name)
            uploadedFileRefs.push(file)
          } else if (isFileLike(file)) {
            formDataToSend.append(`datasetFile[${idx}]`, file, file.name || file.name)
            uploadedFileRefs.push(file)
          } else if (file && file.url) {
            oldFilesMeta.push({ original: file.name || 'file', url: file.url, saved: file.saved || null })
          } else {
            invalidFilesForDraft.push(file)
            console.warn('Skipping invalid file entry (not a File/Blob and no url):', file)
          }
        })
        if (formDataToSend._filePromises.length > 0) {
          await Promise.all(formDataToSend._filePromises)
          delete formDataToSend._filePromises
        }
      }
  
      if (!isnew || oldFilesMeta.length > 0) {
        const dedupedOldFilesMeta = dedupeOldFiles(oldFilesMeta)
        formDataToSend.append('datasetFileOld', 'true')
        formDataToSend.append('datasetFileOldList', JSON.stringify(dedupedOldFilesMeta))
      }
  
      if (invalidFilesForDraft.length > 0) {
        setSubmitting(false)
        const names = invalidFilesForDraft.map(f => f?.name || 'unknown').join(', ')
        snackbar.trigger({ message: `Invalid file(s): ${names}. Please re-add valid files.`, color: 'error', icon: 'mdi-alert' })
        return
      }
  
      if (formData.authors && formData.authors.length > 0) {
        formDataToSend.append('authors', JSON.stringify(cleanAuthors(formData.authors)))
      }
      const uniqueScientificDomainsForDraft = dedupeScientificDomains(validScientificDomains.value)
      if (uniqueScientificDomainsForDraft.length > 0) {
        formDataToSend.append('scientificDomains', JSON.stringify(uniqueScientificDomainsForDraft))
      }
      appendMeasurementFields(formDataToSend, formData, { measurements: validMeasurements.value, samplingPoints: validSamplingPoints.value })
  
      let response_draft = null
      const extractDraftId = (resp) => resp?.data?.dataset?.id ?? resp?.data?.id ?? resp?.data?.result?.id ?? resp?.data?.datasetId ?? null
      const extractDraftDoi = (resp) => resp?.data?.dataset?.doi ?? resp?.data?.doi ?? resp?.data?.result?.doi ?? null
  
      if (isnew) {
        response_draft = await api.post('/api/addDraft', formDataToSend, uploadConfig(callbacks))
        const newId = extractDraftId(response_draft)
        const newDOI = extractDraftDoi(response_draft)
        if (newId && newDOI) {
          formData.id = newId
          formData.draftId = newId
          formData.draftDoi = newDOI
          formData.draft = true
          await delay(1000)
          navigateToDataset(newDOI)
        }
      } else {
        const currentId = formData.draftId || formData.id || route.params.id || formData.draftDoi
        if (currentId) {
          formDataToSend.append('id', String(currentId))
          formDataToSend.append('datasetId', String(currentId))
        }
        response_draft = await api.post('/api/updateDraft/false', formDataToSend, uploadConfig(callbacks))
        const newId = extractDraftId(response_draft)
        const newDOI = extractDraftDoi(response_draft)
        if (newId && newDOI) {
          formData.id = newId
          formData.draftId = newId
          formData.draftDoi = newDOI
          formData.draft = true
          await delay(1000)
          navigateToDataset(newDOI)
        }
      }
  
      markUploadedFilesAsPersisted(formData, uploadedFileRefs)
  
      snackbar.trigger({
        message: response_draft.data.message || 'Draft updated successfully!',
        color: 'success',
        icon: 'mdi-check',
      })
    } catch (error) {
      console.error('Error saving draft:', error)
      const respText = error?.response_draft?.data?.error || error?.response_draft?.data?.message || error?.message || ''
      const draftMatch = respText.match(/Dataset saved as draft with DOI:\s*(DRAFT-[^\s,\.]+)/i)
      if (draftMatch && draftMatch[1]) {
        snackbar.trigger({
          message: 'Failed to save draft',
          color: 'error',
          icon: 'mdi-close',
        })
        await delay(1000)
        navigateToDataset(draftMatch[1])
      } else {
        snackbar.trigger({
          message: respText || 'Failed to save draft',
          color: 'error',
          icon: 'mdi-close',
        })
      }
    } finally {
      setSubmitting(false)
    }
  }

  /**
   * Auto-save draft for form modifications (silent save for UI auto-save feature)
   * Handles both creation and update of drafts without user feedback
   */
  const autoSaveDraft = async (formData, validations, isNew, options = {}) => {
    const { onSuccess = () => {}, onError = () => {} } = options
  
    try {
      if (!formData.authors?.[0]?.email) {
        return
      }
  
      // Relocate anything already persisted from a previous save before
      // building this request's payload.
      relocateAlreadyPersistedFiles(formData)
  
      const getValidationValue = (prop) => {
        if (prop == null) return []
        if (Array.isArray(prop)) return prop
        return (prop?.value || prop) ?? []
      }
  
      const validScientificDomainsArray = getValidationValue(validations.validScientificDomains)
      const validMethodologyKeywordsArray = getValidationValue(validations.validMethodologyKeywords)
      const validMethodologyAcronymsArray = getValidationValue(validations.validMethodologyAcronyms)
      const validMeasurementsArray = getValidationValue(validations.validMeasurements)
      const validSamplingPointsArray = getValidationValue(validations.validSamplingPoints)
  
      const formDataToSend = new FormData()
  
      appendCommonFields(formDataToSend, formData, { methodologyKeywords: validMethodologyKeywordsArray, methodologyAcronyms: validMethodologyAcronymsArray })
  
      // --- Files ---
      let fileIdx = 0
      const oldFilesMeta = []
      const uploadedFileRefs = [] // exact objects appended as new uploads this request
  
      if (formData.datasetFileOld && formData.datasetFileOld.length > 0) {
        for (const fileObj of formData.datasetFileOld.filter(f => !f._deleted)) {
          if (fileObj.file) {
            formDataToSend.append(`datasetFile[${fileIdx}]`, fileObj.file)
            fileIdx++
          } else if (isBlobLike(fileObj.blob)) {
            formDataToSend.append(`datasetFile[${fileIdx}]`, fileObj.blob, fileObj.name)
            fileIdx++
          } else if (fileObj.url) {
            oldFilesMeta.push({ original: fileObj.name, url: fileObj.url, saved: fileObj.saved || null })
          } else {
            // Existing old-file entry that has neither a blob nor a url yet
            // (e.g. one we relocated here client-side without server url).
            // Still send it by name so it isn't dropped as "missing".
            oldFilesMeta.push({ original: fileObj.name, url: null, saved: fileObj.saved || null })
          }
        }
      }
  
      const confirmedFiles = (Array.isArray(formData._confirmedFiles) && formData._confirmedFiles.length > 0)
        ? formData._confirmedFiles
        : (Array.isArray(formData.datasetFile) && formData.datasetFile.length > 0 ? formData.datasetFile : [])
  
      const invalidFilesForDraft = []
      if (confirmedFiles && confirmedFiles.length > 0) {
        confirmedFiles.forEach((file, index) => {
          // relocateAlreadyPersistedFiles() already removed persisted files
          // from this array, so anything here is genuinely new/unpersisted.
          const idx = fileIdx + index
          if (file && isBlobLike(file.blob)) {
            formDataToSend.append(`datasetFile[${idx}]`, file.blob, file.name)
            uploadedFileRefs.push(file)
          } else if (isFileLike(file)) {
            formDataToSend.append(`datasetFile[${idx}]`, file, file.name || file.name)
            uploadedFileRefs.push(file)
          } else if (file && file.url) {
            oldFilesMeta.push({ original: file.name || 'file', url: file.url, saved: file.saved || null })
          } else {
            invalidFilesForDraft.push(file)
          }
        })
      }
  
      if (!isNew || oldFilesMeta.length > 0) {
        const dedupedOldFilesMeta = dedupeOldFiles(oldFilesMeta)
        formDataToSend.append('datasetFileOld', 'true')
        formDataToSend.append('datasetFileOldList', JSON.stringify(dedupedOldFilesMeta))
      }
  
      if (invalidFilesForDraft.length > 0) {
        throw new Error('Some attached files could not be processed for draft save')
      }
  
      if (formData.authors && formData.authors.length > 0) {
        formDataToSend.append('authors', JSON.stringify(cleanAuthors(formData.authors)))
      }
  
      const scientificDomainIds = normalizeScientificDomainIds(validScientificDomainsArray)
      if (scientificDomainIds.length > 0) {
        formDataToSend.append('scientificDomains', JSON.stringify(scientificDomainIds))
      }
  
      appendMeasurementFields(formDataToSend, formData, { measurements: validMeasurementsArray, samplingPoints: validSamplingPointsArray })
  
      const extractDraftId = (resp) => resp?.data?.dataset?.id ?? resp?.data?.id ?? resp?.data?.result?.id ?? resp?.data?.datasetId ?? null
      const extractDraftDoi = (resp) => resp?.data?.dataset?.doi ?? resp?.data?.doi ?? resp?.data?.result?.doi ?? null
  
      let response_draft
      if (isNew) {
        response_draft = await api.post('/api/addDraft', formDataToSend)
      } else {
        const currentId = formData.draftId || formData.id || route.params.id || formData.draftDoi
        if (currentId) {
          formDataToSend.append('id', String(currentId))
          formDataToSend.append('datasetId', String(currentId))
        } else {
          throw new Error('Missing dataset id for draft update')
        }
        response_draft = await api.post('/api/updateDraft/false', formDataToSend)
      }
  
      const newId = extractDraftId(response_draft)
      const newDOI = extractDraftDoi(response_draft)
      if (newId) {
        formData.draftId = newId
        formData.id = newId
        formData.draft = true
      }
  
      // The request succeeded (no exception thrown above) — trust that the
      // files we sent as new uploads are now persisted, since the response
      // carries no file metadata to verify against.
      markUploadedFilesAsPersisted(formData, uploadedFileRefs)
  
      if (newDOI) {
        formData.draftDoi = newDOI
        formData.draft = true
        onSuccess(newDOI)
      }
    } catch (error) {
      console.debug('Auto-draft save failed (non-critical):', error)
      onError(error)
    }
  }

  /**
   * Merge dataset data into form (non-conflicting fields only)
   */
  const mergeDataset = (dataset, formData, fullMeta = true) => {
    const scientificDomainKey = (domain) => {
      if (!hasScientificDomainValue(domain)) return null
      if (typeof domain === 'number') return `id:${domain}`
      if (typeof domain === 'string') return `name:${domain.trim().toLowerCase()}`
      if (typeof domain === 'object') {
        if (domain.id !== null && domain.id !== undefined && domain.id !== '') return `id:${domain.id}`
        const label = String(domain.name || domain.label || '').trim().toLowerCase()
        return label ? `name:${label}` : null
      }
      return null
    }

    const addScientificDomainIfMissing = (domain) => {
      const candidateKey = scientificDomainKey(domain)
      if (!candidateKey) return false

      const alreadyExists = (formData.value.scientificDomains || []).some(existing => scientificDomainKey(existing) === candidateKey)
      if (alreadyExists) return false

      formData.value.scientificDomains.push(domain)
      return true
    }

    // Track which fields received new data
    let fieldsWithNewData = {
      scientificDomains: false,
      methodologyKeywords: false,
      methodologyAcronyms: false,
      measurements: false,
      samplingPoints: false,
      additionalFields: false
    }

    // Extract metadata if available
    const metadata = dataset.metadata || {}
    if (Array.isArray(metadata.contributors) && !(formData.value.contributors || []).length) {
      formData.value.contributors = metadata.contributors.map(person => ({ ...person }))
    }

    // Add title if provided (only if no conflict handled). Prefer metadata, fallback to top-level dataset fields.
    const sourceTitle = (metadata && metadata.title) || dataset.title || dataset.dataset_name || ''
    if (sourceTitle && !formData.value.title && fullMeta) {
      formData.value.title = sourceTitle
    }

    // Add subtitle if provided
    if (metadata.subtitle && !formData.value.subtitle && fullMeta) {
      formData.value.subtitle = metadata.subtitle
    }

    // Add project if provided
    if (metadata.project && !formData.value.project && fullMeta) {
      formData.value.project = metadata.project
    }

    // Add description if provided (only if no conflict handled). Prefer metadata, fallback to top-level dataset description.
    const sourceDescription = (metadata && metadata.description) || dataset.description || ''
    if (sourceDescription && !formData.value.description && fullMeta) {
      formData.value.description = sourceDescription
    }

    // Add language if provided (prefer metadata, fallback to dataset.language)
    const sourceLanguage = (metadata && metadata.language) || dataset.language || ''
    if (sourceLanguage && !formData.value.language) {
      formData.value.language = sourceLanguage
    }

    // Add publisher if provided (prefer metadata, fallback to dataset.publisher)
    const sourcePublisher = (metadata && metadata.publisher) || dataset.publisher || ''
    if (sourcePublisher && !formData.value.publisher) {
      formData.value.publisher = sourcePublisher
    }

    // Add scientific domains from a single source to avoid duplicate
    // entries when API returns both metadata.category and dataset.categories.
    const categoriesSource = dataset.categories ?? metadata.category
    if (categoriesSource) {
      const categories = Array.isArray(categoriesSource) ? categoriesSource : [categoriesSource]
      categories.forEach(cat => {
        if (addScientificDomainIfMissing(cat)) {
          fieldsWithNewData.scientificDomains = true
        }
      })
    }

    formData.value.scientificDomains = dedupeScientificDomains(formData.value.scientificDomains)

    // Add sample type(s) if provided; the form holds them as an array of strings
    const hasText = (list) => Array.isArray(list) && list.some(v => typeof v === 'string' && v.trim())
    if (metadata.sampleType && !hasText(formData.value.sampleType) && fullMeta) {
      const types = (Array.isArray(metadata.sampleType) ? metadata.sampleType : [metadata.sampleType])
        .map(t => String(t).trim()).filter(Boolean)
      if (types.length) formData.value.sampleType = types
    }

    // Add sampling dates if provided
    const hadSampleDates = hasText(formData.value.sampleDate)
    const hadPeriods = Array.isArray(formData.value.samplePeriods) && formData.value.samplePeriods.some(p => p && (p.start || p.end))
    if (metadata.sampleDate && !hadSampleDates && !hadPeriods && fullMeta) {
      const arr = (Array.isArray(metadata.sampleDate) ? metadata.sampleDate : [metadata.sampleDate]).filter(d => typeof d === 'string' && d)
      if (arr.length) {
        formData.value.sampleDateType = 'date'
        formData.value.sampleDate = arr
      }
    }
    const hasPeriod = (list) => Array.isArray(list) && list.some(p => p && (p.start || p.end))
    if (metadata.samplePeriods && !hasPeriod(formData.value.samplePeriods) && !hadSampleDates && !hasText(formData.value.sampleDate) && fullMeta) {
      const arr = (Array.isArray(metadata.samplePeriods) ? metadata.samplePeriods : [metadata.samplePeriods])
        .filter(p => p && typeof p === 'object' && ('start' in p || 'end' in p))
        .map(p => ({ start: p.start || '', end: p.end || '' }))
      if (arr.length) {
        formData.value.sampleDateType = 'period'
        formData.value.samplePeriods = arr
      }
    }

    // Add DOI if provided
    const sourceCitationDoi = metadata.citationDoi || metadata.citationdoi || dataset.citationDoi
    if (sourceCitationDoi && normalizeCitationDoiList(formData.value.citationDoi, { keepEmpty: false }).length === 0 && fullMeta) {
      formData.value.citationDoi = normalizeCitationDoiList(sourceCitationDoi)
    }

    // Add access type if provided
    if (metadata.accessType && !formData.value.accessType && fullMeta) {
      formData.value.accessType = metadata.accessType
    }

    // Add Embargo date if provided
    if (metadata.embargoDate && !formData.value.embargoDate && fullMeta) {
      formData.value.embargoDate = metadata.embargoDate
    }

    // Add funding if provided
    if (metadata.fundings && formData.value.fundings.length === 1 && formData.value.fundings[0] === '' ) {
      formData.value.fundings = metadata.fundings
    }

    // Add license if provided
    if (metadata.license && !formData.value.license && fullMeta) {
      formData.value.license = metadata.license
    }

    // Add identifiers if provided
    if (metadata.igsn && !formData.value.igsn && fullMeta) {
      formData.value.igsn = metadata.igsn
    }

    if (metadata.swhid && !formData.value.swhid && fullMeta) {
      formData.value.swhid = metadata.swhid
    }

    if (metadata.RAiD && !formData.value.RAiD && fullMeta) {
      formData.value.RAiD = metadata.RAiD
    }

    if (metadata.pidinst && !formData.value.pidinst && fullMeta) {
      formData.value.pidinst = metadata.pidinst
    }

    if (metadata.grantid && !formData.value.grantid && fullMeta) {
      formData.value.grantid = metadata.grantid
    }

    // Add methodology keywords if provided
    if (metadata.methodologyKeywords && Array.isArray(metadata.methodologyKeywords)) {

      metadata.methodologyKeywords.forEach(kw => {
        // Only add if has keyword (description can be empty)
        if (kw.keyword && kw.keyword.trim()) {
          
          // Check if keyword exists
          const existingIndex = formData.value.methodologyKeywords.findIndex(k => k.keyword === kw.keyword)
          
          if (existingIndex !== -1) {
            // Keyword exists - update it if new description is better (non-empty)
            if (kw.description && kw.description.trim()) {
              formData.value.methodologyKeywords[existingIndex].description = kw.description
              fieldsWithNewData.methodologyKeywords = true
            }
          } else {
            // New keyword, add it
            formData.value.methodologyKeywords.push({
              keyword: kw.keyword,
              description: kw.description || ''
            })
            fieldsWithNewData.methodologyKeywords = true
          }
        }
      })
    }

    // Add methodology acronyms if provided
    if (metadata.methodologyAcronyms && Array.isArray(metadata.methodologyAcronyms)) {
      // Clear existing empty methodology acronyms first
      const hasAnyFilledAcronyms = formData.value.methodologyAcronyms.some(acr => acr.acronym?.trim())
      if (!hasAnyFilledAcronyms) {
        formData.value.methodologyAcronyms = []
      }

      metadata.methodologyAcronyms.forEach(acr => {
        // Only add if has acronym (description can be empty)
        if (acr.acronym && acr.acronym.trim()) {
          const exists = formData.value.methodologyAcronyms.some(a => a.acronym === acr.acronym)
          if (!exists) {
            formData.value.methodologyAcronyms.push({
              acronym: acr.acronym,
              description: acr.description || ''
            })
            fieldsWithNewData.methodologyAcronyms = true
          }
        }
      })
    }

    // Add keywords if provided
    if (metadata.keywords && Array.isArray(metadata.keywords)) {
      metadata.keywords.forEach(kw => {
        if (kw && kw.trim() && !formData.value.keywords.includes(kw)) {
          if (formData.value.keywords.length === 1 && formData.value.keywords[0] === '' ) {
            formData.value.keywords = [kw]
          } else {
            formData.value.keywords.push(kw)
          }
        }
      })
    }

    // Add measurements if provided
    if (metadata.measurements && Array.isArray(metadata.measurements) && fullMeta) {
      if (metadata.measurements.length && formData.value.measurements.every(m => !m.nature?.trim() && !m.abbreviation?.trim() && !m.unit?.trim())) {
        formData.value.measurements = []
      }
      metadata.measurements.forEach(m => {
        const exists = formData.value.measurements.some(meas => meas.nature === m.nature)
        if (!exists) {
          formData.value.measurements.push({
            nature: m.nature || '',
            abbreviation: m.abbreviation || '',
            unit: m.unit || ''
          })
          fieldsWithNewData.measurements = true
        }
      })
      if (formData.value.measurements.length) formData.value.noMeasurement = false
    } else if (fullMeta && (!metadata.measurements || !Array.isArray(metadata.measurements) || metadata.measurements.length === 0)) {
      // Only set `noMeasurement` when doing a full metadata merge and
      // the source metadata explicitly has no measurements.
      formData.value.noMeasurement = true
    }

    // Add sampling points if provided
    if (metadata.samplingPoints && Array.isArray(metadata.samplingPoints) && fullMeta) {
      if (metadata.samplingPoints.length && formData.value.samplingPoints.every(p => !p.name?.trim() && !p.longitude && !p.latitude)) {
        formData.value.samplingPoints = []
      }
      metadata.samplingPoints.forEach(sp => {
        const exists = formData.value.samplingPoints.some(p => p.name === sp.name)
        if (!exists) {
          formData.value.samplingPoints.push({
            name: sp.name || '',
            coordinateSystem: sp.coordinateSystem || 'WGS84 Greenwich',
            abbreviation: sp.abbreviation || '',
            longitude: sp.longitude || '',
            latitude: sp.latitude || '',
            elevation: sp.elevation || '',
            description: sp.description || ''
          })
          fieldsWithNewData.samplingPoints = true
        }
      })
    }

    // Add additional fields if provided
    if (metadata.additionalFields && Array.isArray(metadata.additionalFields)) {
      metadata.additionalFields.forEach(af => {
        const exists = formData.value.additionalFields.some(f => f.name === af.name)
        if (!exists) {
          formData.value.additionalFields.push({
            name: af.name || '',
            value: af.value || ''
          })
          fieldsWithNewData.additionalFields = true
        }
      })
    }

    // Add authors if provided
    if (metadata.authors && Array.isArray(metadata.authors)) {
      metadata.authors.forEach(author => {
        // Email is ignored: same name with a different/missing email is the same author; existing authors are never modified
        const norm = (v) => String(v || '').trim().toLowerCase()
        const exists = formData.value.authors.some(a =>
          norm(a.firstname) === norm(author.firstname) && norm(a.lastname) === norm(author.lastname)
        )
        if (!exists) {
          formData.value.authors.push({
            firstname: author.firstname || '',
            lastname: author.lastname || '',
            email: author.email || '',
            orcid: author.orcid || '',
            institution: author.institution || ''
          })
          fieldsWithNewData.authors = true
        }
      })
    }

    // Clean up empty instances in array fields - ONLY for fields that received new data
    // Remove empty authors only if new authors were added
    if (fieldsWithNewData.authors ) {
      formData.value.authors = formData.value.authors.filter(author =>
        author.firstname?.trim() || author.lastname?.trim() || author.email?.trim()
      )
    }

    // Remove empty scientific domains only if new domains were added
    if (fieldsWithNewData.scientificDomains) {
      formData.value.scientificDomains = formData.value.scientificDomains.filter(domain =>
        hasScientificDomainValue(domain)
      )
    }

    // Remove empty methodology keywords only if new ones were added
    if (fieldsWithNewData.methodologyKeywords) {
      formData.value.methodologyKeywords = formData.value.methodologyKeywords.filter(kw =>
        kw.keyword?.trim() || kw.description?.trim()
      )
    }

    // Remove empty methodology acronyms only if new ones were added
    if (fieldsWithNewData.methodologyAcronyms) {
      formData.value.methodologyAcronyms = formData.value.methodologyAcronyms.filter(acr =>
        acr.acronym?.trim() || acr.description?.trim()
      )
    }

    // Remove empty measurements only if new ones were added
    if (fieldsWithNewData.measurements) {
      formData.value.measurements = formData.value.measurements.filter(m =>
        m.nature?.trim() || m.abbreviation?.trim() || m.unit?.trim()
      )
    }

    // Remove empty sampling points only if new ones were added
    if (fieldsWithNewData.samplingPoints) {
      formData.value.samplingPoints = formData.value.samplingPoints.filter(sp =>
        sp.name?.trim() || sp.coordinateSystem?.trim() || sp.abbreviation?.trim() || 
        sp.longitude?.trim() || sp.latitude?.trim() || sp.elevation?.trim() || sp.description?.trim()
      )
      // also remove if coordinateSystem contains WGS84 Greenwich but no other fields are filled
      formData.value.samplingPoints = formData.value.samplingPoints.filter(sp => {
        const isWGS84Only = sp.coordinateSystem === 'WGS84 Greenwich' && 
          !sp.name?.trim() && !sp.abbreviation?.trim() && 
          !sp.longitude?.trim() && !sp.latitude?.trim() && 
          !sp.elevation?.trim() && !sp.description?.trim()
        return !isWGS84Only
      })
    }

    // Remove empty additional fields only if new ones were added
    if (fieldsWithNewData.additionalFields) {
      formData.value.additionalFields = formData.value.additionalFields.filter(af =>
        af.name?.trim() || af.value?.trim()
      )
    }

    // Remove empty keywords only if new ones were added
    if (fieldsWithNewData.keywords) {
      formData.value.keywords = formData.value.keywords.filter(kw =>
        kw?.trim()
      )
    }

     // Remove empty fundings only if new ones were added
     if (fieldsWithNewData.fundings) {
      formData.value.fundings = formData.value.fundings.filter(f =>
        f?.trim()
      )
    }

    snackbar.trigger({
      message: 'Dataset information loaded into form. Please review and modify as needed.',
      color: 'success',
      icon: 'mdi-check-circle',
    })
  }

  /**
   * Handle dataset selection from metadata help dialog
   * Fetch full dataset by ID, check for conflicts and show merge confirmation if needed
   */
  const handleDatasetSelected = async (dataset, callbacks) => {
    const { closeDialog, setLoading, setConflicts, setPendingDataset, showMergeDialog } = callbacks
    
    try {
      // Close metadata help dialog
      closeDialog()

      // Fetch full dataset by ID to get all metadata
      setLoading(true)
      const response = await api.get('/api/data/searchById', {
        params: { datasetId: dataset.id, metadataLoad: true }
      })

      setLoading(false)

      if (response.data && response.data.result) {
        const fullDataset = response.data.result
        
        // Check for conflicts using the full dataset
        const conflicts = checkConflicts(fullDataset, callbacks.formData, callbacks.conflictDisplayOptions || {})

        if (conflicts.length > 0) {
          // Show merge confirmation dialog
          setConflicts(conflicts)
          setPendingDataset(fullDataset)
          showMergeDialog()
        } else {
          // No conflicts, merge directly
          mergeDataset(fullDataset, callbacks.formData, false)
        }
      } else {
        throw new Error('Invalid response format')
      }
    } catch (error) {
      setLoading(false)
      console.error('Error handling dataset selection:', error)
      snackbar.trigger({
        message: 'Error loading dataset information: ' + (error.response?.data?.error || error.message),
        color: 'error',
        icon: 'mdi-close',
      })
    }
  }

  //** Check if user is admin */
  const isAdmin = () => {
    const user = useAuthStore().user
    return user.roles.includes('ROLE_ADMIN') || user.roles.includes('ROLE_RESTRICTED_ADMIN') || false
  }

  /**
   * Submit dataset - handles form submission with duplicate detection
   */
  const submitDataset = async (formData, callbacks, isnew, dataset = null, draft) => {
    const {
      getMissingFields,
      showMissingDialog,
      validateForm,
      setSubmitting,
      setLastResponse,
      setDuplicateId,
      setTitleDuplicate,
      setFileDuplicate,
      navigateToDataset,
      validMethodologyKeywords,
      validMethodologyAcronyms,
      validScientificDomains,
      validMeasurements,
      validSamplingPoints
    } = callbacks
  
    const missingFields = getMissingFields(formData)
    if (missingFields.length > 0) {
      showMissingDialog(missingFields)
      return
    }
  
    if (!isnew && !draft) {
      if (formData.accessType !== 'Embargo' && formData.embargoDate !== dataset.embargoDate) {
        formData.embargoDate = ''
      }
  
      const modifiedfields = await checkModifiedFields(dataset, formData)
      if (modifiedfields.length === 0) {
        snackbar.trigger({
          message: 'No changes detected in the form.',
          color: 'primary',
          icon: 'mdi-information',
        })
        return
      }
      else if (
        (modifiedfields.length === 1 && modifiedfields[0] === 'accessType') ||
        (modifiedfields.length === 1 && modifiedfields[0] === 'embargoDate') ||
        (modifiedfields.length === 2 && modifiedfields.includes('accessType') && modifiedfields.includes('embargoDate') && formData.accessType === 'Embargo')
      ) {
        if (isAdmin()) {
          try {
            const response = await api.post('/api/data/db-modify', { id: window.location.href.split('/')[window.location.href.split('/').length - 1], key: 'accessType', embargoDate: formData.embargoDate ? formData.embargoDate : null, value: formData.accessType })
            snackbar.trigger({
              message: response.data.message,
              color: 'success',
              icon: 'mdi-check',
            })
            await delay(1000)
            navigateToDataset(response.data.doi)
          } catch (error) {
            console.error('Error submitting dataset:', error)
            snackbar.trigger({
              message: error.response?.data?.error || 'Failed to submit dataset',
              color: 'error',
              icon: 'mdi-close',
            })
          }
          return
        } else {
          snackbar.trigger({
            message: 'Only administrators can modify the access type or embargo date with no other changes.',
            color: 'warning',
            icon: 'mdi-alert',
          })
          return
        }
      }
      else if (modifiedfields.length === 1 && modifiedfields[0] === 'license' && isAdmin()) {
        try {
          const response = await api.post('/api/data/db-modify', { id: window.location.href.split('/')[window.location.href.split('/').length - 1], key: 'license', value: formData.license })
          snackbar.trigger({
            message: response.data.message || 'Dataset submitted successfully!',
            color: 'success',
            icon: 'mdi-check',
          })
          await delay(1000)
          navigateToDataset(response.data.doi)
        } catch (error) {
          console.error('Error submitting dataset:', error)
          snackbar.trigger({
            message: error.response?.data?.error || 'Failed to submit dataset',
            color: 'error',
            icon: 'mdi-close',
          })
        }
        return
      }
      if (modifiedfields.length === 1 && modifiedfields[0] === 'license' && !isAdmin()) {
        snackbar.trigger({
          message: 'Only administrators can modify the license with no other changes.',
          color: 'warning',
          icon: 'mdi-alert',
        })
        return
      }
      else if (modifiedfields.length === 2 && modifiedfields.includes('license') && modifiedfields.includes('accessType') && !isAdmin()) {
        snackbar.trigger({
          message: 'You cannot modify only license and access type together.',
          color: 'primary',
          icon: 'mdi-information',
        })
        return
      }
      else if (modifiedfields.length === 2 && modifiedfields.includes('license') && modifiedfields.includes('accessType') && isAdmin()) {
        try {
          const id = window.location.href.split('/')[window.location.href.split('/').length - 1]
          const responseLicense = await api.post('/api/data/db-modify', { id, key: 'license', value: formData.license })
          const responseAccessType = await api.post('/api/data/db-modify', { id, key: 'accessType', embargoDate: formData.embargoDate ? formData.embargoDate : null, value: formData.accessType })
          snackbar.trigger({
            message: (responseLicense.data.message || 'License updated successfully!') + ' ' + (responseAccessType.data.message || 'Access type updated successfully!'),
            color: 'success',
            icon: 'mdi-check',
          })
          await delay(1000)
          navigateToDataset(responseLicense.data.doi || responseAccessType.data.doi)
        } catch (error) {
          console.error('Error submitting dataset:', error)
          snackbar.trigger({
            message: error.response?.data?.error || 'Failed to submit dataset',
            color: 'error',
            icon: 'mdi-close',
          })
        }
        return
      }
    }
  
    const isValid = await validateForm()
    if (!isValid) {
      return
    }

    // DOI is the only mandatory part of a citationDoi entry; author/title are
    // optional but can't be filled in without a DOI attached to them.
    const invalidCitationDoiEntries = getInvalidCitationDoiEntries(formData.citationDoi)
    if (invalidCitationDoiEntries.length > 0) {
      snackbar.trigger({
        message: 'Each Citation DOI entry with an Author and/or Title must also include a DOI. Please add the missing DOI(s) or clear the Author/Title.',
        color: 'error',
        icon: 'mdi-alert',
      })
      return
    }
  
    relocateAlreadyPersistedFiles(formData)
  
    setSubmitting(true)
  
    try {
      const formDataToSend = new FormData()
  
      appendCommonFields(formDataToSend, formData, { methodologyKeywords: validMethodologyKeywords, methodologyAcronyms: validMethodologyAcronyms })
  
      // --- Files ---
      let fileIdx = 0
      if (!isnew && formData.datasetFileOld && formData.datasetFileOld.length > 0) {
        for (const fileObj of formData.datasetFileOld.filter(f => !f._deleted)) {
          if (fileObj.file) {
            formDataToSend.append(`datasetFile[${fileIdx}]`, fileObj.file)
            fileIdx++
          } else if (isBlobLike(fileObj.blob)) {
            formDataToSend.append(`datasetFile[${fileIdx}]`, fileObj.blob, fileObj.name)
            fileIdx++
          }
          // existing file (url or name-only) => do not download here
        }
      }
  
      const confirmedFiles = (Array.isArray(formData._confirmedFiles) && formData._confirmedFiles.length > 0)
        ? formData._confirmedFiles
        : (Array.isArray(formData.datasetFile) && formData.datasetFile.length > 0 ? formData.datasetFile : [])
      const invalidFilesForSubmit = []
      const oldFilesFromConfirmed = []
      if (confirmedFiles && confirmedFiles.length > 0) {
        if (!formDataToSend._filePromises) formDataToSend._filePromises = []
        confirmedFiles.forEach((file, index) => {
          const idx = fileIdx + index
  
          if (file && isBlobLike(file.blob)) {
            formDataToSend.append(`datasetFile[${idx}]`, file.blob, file.name)
          } else if (isFileLike(file)) {
            formDataToSend.append(`datasetFile[${idx}]`, file, file.name || file.name)
          } else if (file && file.url) {
            oldFilesFromConfirmed.push({
              original: file.name || 'file',
              url: file.url,
              saved: file.saved || null
            })
          } else {
            invalidFilesForSubmit.push(file)
            console.warn('Skipping invalid file entry (not a File/Blob and no url):', file)
          }
        })
        if (formDataToSend._filePromises.length > 0) {
          await Promise.all(formDataToSend._filePromises)
          delete formDataToSend._filePromises
        }
      }
  
      if (invalidFilesForSubmit.length > 0) {
        setSubmitting(false)
        const names = invalidFilesForSubmit.map(f => f?.name || 'unknown').join(', ')
        snackbar.trigger({ message: `Invalid file(s): ${names}. Please re-add valid files.`, color: 'error', icon: 'mdi-alert' })
        return
      }
  
        const oldFilesToSend = (Array.isArray(formData.datasetFileOld) ? formData.datasetFileOld : []).filter(f => !f._deleted).map(f => ({
          original: f.name,
          url: f.url || null,
          saved: f.saved || null
        }))
        oldFilesToSend.push(...oldFilesFromConfirmed)
        const dedupedOldFilesToSend = dedupeOldFiles(oldFilesToSend)
        if (dedupedOldFilesToSend.length > 0) {
          formDataToSend.append('datasetFileOld', 'true')
          formDataToSend.append('datasetFileOldList', JSON.stringify(dedupedOldFilesToSend))
        } else {
          formDataToSend.append('datasetFileOld', 'true')
          formDataToSend.append('datasetFileOldList', JSON.stringify([]))
        }
  
      if (formData.authors && formData.authors.length > 0) {
        formData.authors = cleanAuthors(formData.authors)
        formDataToSend.append('authors', JSON.stringify(formData.authors))
      }
      const uniqueScientificDomains = dedupeScientificDomains(validScientificDomains)
      if (uniqueScientificDomains.length > 0) {
        formDataToSend.append('scientificDomains', JSON.stringify(uniqueScientificDomains))
      }
      appendMeasurementFields(formDataToSend, formData, { measurements: validMeasurements, samplingPoints: validSamplingPoints })
  
      let response = null
      if (draft) {
        try {
          const currentId = route.params.id || formData.id
          if (currentId) {
            formDataToSend.append('id', currentId)
          }
          response = await api.post('/api/updateDraft/true', formDataToSend, uploadConfig(callbacks))
        } catch (error) {
          if (error.status === 403) {
            snackbar.trigger({
              message: 'You do not have permission to modify this dataset.',
              color: 'error',
              icon: 'mdi-close',
            })
          } else {
            snackbar.trigger({
              message: error.message || 'Failed to submit dataset',
              color: 'error',
              icon: 'mdi-close',
            })
          }
          return
        }
      } else {
        if (isnew) {
          response = await api.post('/api/addDataset', formDataToSend, uploadConfig(callbacks))
          const newId = response.data?.dataset?.id
          if (newId) {
            formData.id = newId
          }
        } else {
          const currentId = route.params.id || formData.id
          if (currentId) {
            formDataToSend.append('id', currentId)
          }
          try {
            response = await api.post('/api/updateDataset', formDataToSend, uploadConfig(callbacks))
          } catch (error) {
            if (error.status === 403) {
              snackbar.trigger({
                message: 'You do not have permission to modify this dataset.',
                color: 'error',
                icon: 'mdi-close',
              })
            } else {
              snackbar.trigger({
                message: error.message || 'Failed to submit dataset',
                color: 'error',
                icon: 'mdi-close',
              })
            }
            return
          }
        }
      }
      setLastResponse(response)
  
      snackbar.trigger({
        message: 'Dataset submitted successfully!',
        color: 'success',
        icon: 'mdi-check',
      })
  
      await delay(1000)
      navigateToDataset(response.data.dataset.doi)
    } catch (error) {
      console.error('Error submitting dataset:', error)
      const errorMessage = error.response?.data?.error || error.response?.data?.message || error.message || 'Failed to submit dataset'
  
      const savedDraftMatch = (errorMessage || '').match(/Dataset saved as draft with DOI:\s*(DRAFT-[^\s,\.]+)/i)
      if (savedDraftMatch && savedDraftMatch[1]) {
        snackbar.trigger({ message: 'Failed to submit dataset : ' + errorMessage, color: 'error', icon: 'mdi-close' })
        await delay(1000)
        navigateToDataset(savedDraftMatch[1])
        return
      }
  
      const status = error.response?.status
      const duplicateDetected = status === 409 || /already exists|duplicate|already used|already used/i.test(errorMessage || '')
  
      if (duplicateDetected) {
        const idMatch = (errorMessage || '').match(/Dataset ID:\s*(\d+)/)
        if (idMatch && idMatch[1]) {
          setDuplicateId && setDuplicateId(idMatch[1])
        }
  
        const titleHint = /title/i.test(errorMessage || '')
        const fileHint = /file|filename|file name/i.test(errorMessage || '')
  
        if (typeof setTitleDuplicate === 'function') {
          setTitleDuplicate(titleHint ? (errorMessage || 'Title already used') : '')
        }
        if (typeof setFileDuplicate === 'function') {
          let map = {}
          if (fileHint) {
            map['__generic__'] = errorMessage || 'File name already used'
          }
          setFileDuplicate(map)
        }
      } else {
        snackbar.trigger({
          message: errorMessage,
          color: 'error',
          icon: 'mdi-close',
        })
      }
    } finally {
      setSubmitting(false)
    }
  }

  const uploadConfig = (callbacks) => ({
    onUploadProgress: (e) => {
      if (!e.total) return
      callbacks.onUploadProgress?.(Math.min(100, Math.round((e.loaded * 100) / e.total)))
    }
  })

  /**check what fields were modified */
  const checkModifiedFields = async (dataset, formData) => {
    const modifiedFields = []

    // Normalize dataset parameter: accept either a ref (`{ value: ... }`) or a plain object (or null)
    const ds = (dataset && typeof dataset === 'object' && Object.prototype.hasOwnProperty.call(dataset, 'value')) ? dataset.value : (dataset || {})

    if (ds.title !== formData.title) modifiedFields.push('title')
    if (ds.subtitle !== formData.subtitle) modifiedFields.push('subtitle')
    if (ds.project !== formData.project) modifiedFields.push('project')
    if (ds.description !== formData.description) modifiedFields.push('description')
    if (ds.language !== formData.language) modifiedFields.push('language')
    if (toComparablePublisher(ds.publisher) !== toComparablePublisher(formData.publisher)) modifiedFields.push('publisher')

    if (JSON.stringify(ds.sampleType) !== JSON.stringify(formData.sampleType)) modifiedFields.push('sampleType')
    if (toComparableSampleDate(ds.sampleDate) !== toComparableSampleDate(formData.sampleDate)) modifiedFields.push('sampleDate')
    if ((ds.sampleDateType || 'date') !== (formData.sampleDateType || 'date')) modifiedFields.push('sampleDateType')
    const comparablePeriods = (list) => JSON.stringify((Array.isArray(list) ? list : [])
      .map(p => ({ start: String(p?.start ?? '').trim(), end: String(p?.end ?? '').trim() }))
      .filter(p => p.start || p.end))
    if (comparablePeriods(ds.samplePeriods) !== comparablePeriods(formData.samplePeriods)) modifiedFields.push('samplePeriods')
    if (ds.samplePeriodStart !== formData.samplePeriodStart) modifiedFields.push('samplePeriodStart')
    if (ds.samplePeriodEnd !== formData.samplePeriodEnd) modifiedFields.push('samplePeriodEnd')
    const datasetCitationDoi = normalizeCitationDoiList(ds.citationDoi, { keepEmpty: false })
    const formCitationDoi = normalizeCitationDoiList(formData.citationDoi, { keepEmpty: false })
    if (JSON.stringify(datasetCitationDoi) !== JSON.stringify(formCitationDoi)) modifiedFields.push('citationDoi')
    if (ds.igsn !== formData.igsn) modifiedFields.push('igsn')
    if (ds.swhid !== formData.swhid) modifiedFields.push('swhid')
    if (ds.RAiD !== formData.RAiD) modifiedFields.push('RAiD')
    if (ds.pidinst !== formData.pidinst) modifiedFields.push('pidinst')
    if (ds.grantid !== formData.grantid) modifiedFields.push('grantid')
    if (ds.accessType !== formData.accessType) modifiedFields.push('accessType')
    if (ds.embargoDate !== formData.embargoDate) modifiedFields.push('embargoDate')
    if (ds.license !== formData.license) modifiedFields.push('license')

    // For array fields, check for differences in content
    const arrayFields = ['scientificDomains', 'methodologyKeywords', 'methodologyAcronyms', 'measurements', 'samplingPoints', 'additionalFields', 'authors', 'contributors', 'keywords', 'fundings']
    for (const field of arrayFields) {
      if (field === 'authors') {
        try {
          const datasetArray = Array.isArray(ds[field]) ? ds[field] : []

          // Normalize dataset authors to a minimal comparable shape
          const normDatasetAuthors = datasetArray.map(a => ({
            firstname: a.firstname || '',
            lastname: a.lastname || '',
            email: a.email || '',
            orcid: a.orcid || '',
            institution: a.institution || ''
          }))

          // Normalize form authors: resolve institution IDs to names when needed
          const formAuthorsRaw = Array.isArray(formData.authors) ? formData.authors : []
          const normFormAuthors = []
          for (const a of formAuthorsRaw) {
            const copy = {
              firstname: a.firstname || '',
              lastname: a.lastname || '',
              email: a.email || '',
              orcid: a.orcid || '',
              institution: a.institution || ''
            }
            normFormAuthors.push(copy)
          }

          if (JSON.stringify(normDatasetAuthors) !== JSON.stringify(normFormAuthors)) {
            modifiedFields.push(field)
          }
        } catch (e) {
          console.error('Error comparing authors:', e)
        }
      } else if (field === 'fundings') {
        if (ds[field].length === 0 && formData[field].length === 0) {
          // Both undefined or empty, consider as no modification
          continue
        }
        if (ds[field].length === 0 && formData[field] && formData[field].length > 0) { // field was empty before but now has values, consider as modified
          modifiedFields.push(field)
          continue
        }
        if (formData[field].length === 0 && ds[field] && ds[field].length > 0) { // field had values before but now is empty, consider as modified
          modifiedFields.push(field)
          continue
        }
        try {
          const datasetArray = Array.isArray(ds[field]) ? ds[field] : []
          // Resolve form funding IDs to names when necessary
          const formFundingsRaw = Array.isArray(formData.fundings) ? formData.fundings : []

          if (JSON.stringify(datasetArray) !== JSON.stringify(formFundingsRaw)) {
            modifiedFields.push(field)
          }
        } catch (e) {
          console.error('Error comparing fundings:', e)
        }
      } else if (field === 'scientificDomains') {
        const datasetArray = dedupeScientificDomains(Array.isArray(ds[field]) ? ds[field] : [])
        const formDataArray = dedupeScientificDomains(Array.isArray(formData[field]) ? formData[field] : [])
        if (JSON.stringify(datasetArray) !== JSON.stringify(formDataArray)) {
          modifiedFields.push(field)
        }
      } else {
        const datasetArray = Array.isArray(ds[field]) ? ds[field] : []
        const formDataArray = Array.isArray(formData[field]) ? formData[field] : []
        if (JSON.stringify(datasetArray) !== JSON.stringify(formDataArray)) {
          modifiedFields.push(field)
        }
      }
    }

    // Detect changes in dataset files: removed old files or newly added files
    try {
      // Check for newly added files (modify flow puts them in _confirmedFiles)
      const hasNewConfirmed = Array.isArray(formData._confirmedFiles) && formData._confirmedFiles.length > 0
      if (formData.datasetFile.length !== 0 || hasNewConfirmed) {
        modifiedFields.push('datasetFile')
      }

      // Check for removed/modified existing files (_deleted flag or list length change)
      try {
        const datasetArray = Array.isArray(ds["datasetFileOld"]) ? ds["datasetFileOld"] : []

        // Normalize dataset files to a minimal comparable shape
        const normDatasetFileOld = datasetArray.map(a => ({
          name: a.name || '',
          url: a.url || '',
          saved: a.saved || ''
        }))

        const formFileOldRaw = Array.isArray(formData.datasetFileOld) ? formData.datasetFileOld : []
        // Include only non-deleted entries for comparison (deleted = removed by user)
        const normFormFileOld = formFileOldRaw
          .filter(a => !a._deleted)
          .map(a => ({
            name: a.name || '',
            url: a.url || '',
            saved: a.saved || ''
          }))

        if (JSON.stringify(normDatasetFileOld) !== JSON.stringify(normFormFileOld)) {
          modifiedFields.push('datasetFileOld')
        }
      } catch (e) {
        console.error('Error comparing FileOld:', e)
      }
    } catch (e) {
      console.warn('Error comparing dataset files for modifications:', e)
    }

    return modifiedFields
  }

  return {
    hasScientificDomainValue,
    showAutoload,
    checkConflicts,
    handleMergeConfirm,
    handleMergeCancel,
    saveDraft,
    autoSaveDraft,
    mergeDataset,
    handleDatasetSelected,
    createArrayHelpers,
    createValidationComputed,
    createInitialFormData,
    normalizeTemplateMetadata,
    getMissingRequiredFields,
    submitDataset
  }
}
