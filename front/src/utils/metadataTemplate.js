export const normalizeCitationDoiList = (value, options = {}) => {
  const { keepEmpty = true } = options

  if (typeof value === 'string') {
    const trimmed = value.trim()
    if (trimmed.startsWith('[') && trimmed.endsWith(']')) {
      try {
        const parsed = JSON.parse(trimmed)
        if (Array.isArray(parsed)) {
          value = parsed
        }
      } catch (e) {
        // Keep legacy/plain string value when parsing fails.
      }
    }
  }

  const source = Array.isArray(value)
    ? value
    : (value === null || value === undefined ? [] : [value])

  // Convert items to object format { doi, author, title }
  const normalized = source
    .map((item) => {
      if (item === null || item === undefined) {
        return { doi: '', author: '', title: '' }
      }
      // If it's already an object with doi property, use it
      if (typeof item === 'object' && item.doi !== undefined) {
        return {
          doi: String(item.doi || '').trim(),
          author: String(item.author || '').trim(),
          title: String(item.title || '').trim()
        }
      }
      // If it's a string, treat it as DOI (backward compatibility)
      return {
        doi: String(item).trim(),
        author: '',
        title: ''
      }
    })

  if (!keepEmpty) {
    return normalized.filter(item => item.doi)
  }

  if (normalized.length === 0) {
    return [{ doi: '', author: '', title: '' }]
  }

  return normalized
}

/**
 * Returns citationDoi entries that have an author and/or title filled in
 * but are missing the DOI itself. DOI is the only mandatory field per entry;
 * author/title are optional companions to it, so this catches the case
 * where someone filled in author/title and forgot the DOI.
 */
export const getInvalidCitationDoiEntries = (value) => {
  const normalized = normalizeCitationDoiList(value, { keepEmpty: true })
  return normalized.filter((item) => !item.doi && (item.author || item.title))
}

export const normalizeTemplateMetadata = (template) => {
  const source = template && typeof template === 'object' ? template : {}
  const sourceMetadata = source.metadata && typeof source.metadata === 'object' ? source.metadata : {}
  const metadata = Object.assign({}, sourceMetadata, source)

  const toArray = (value) => {
    if (Array.isArray(value)) return value
    if (value === null || value === undefined || value === '') return []
    return [value]
  }

  const toString = (value) => (value === null || value === undefined ? '' : String(value).trim())

  // Entities (publisher, funders, institutions) are exported as {name, ror};
  // the form resolves them by label or id, so reduce them to a string.
  const toEntity = (value) => {
    if (value && typeof value === 'object') return toString(value.id ?? value.name ?? value.label)
    return toString(value)
  }

  const normalizedMetadata = Object.assign({}, metadata)

  if (metadata.publisher) normalizedMetadata.publisher = toEntity(metadata.publisher)

  const rawKeywords = toArray(metadata.keywords ?? source.keywords)
  normalizedMetadata.keywords = rawKeywords.map((keyword) => toString(keyword)).filter(Boolean)

  const rawFundings = toArray(metadata.fundings ?? source.fundings)
  normalizedMetadata.fundings = rawFundings.map((funding) => toEntity(funding)).filter(Boolean)

  const rawMethodology = toArray(metadata.methodologyKeywords ?? source.methodologyKeywords ?? metadata.methodology ?? source.methodology)
  normalizedMetadata.methodologyKeywords = rawMethodology
    .map((item) => ({
      keyword: toString(item?.keyword),
      description: toString(item?.description)
    }))
    .filter((item) => item.keyword || item.description)

  const rawAcronyms = toArray(metadata.acronyms ?? source.acronyms ?? metadata.methodologyAcronyms ?? source.methodologyAcronyms)
  normalizedMetadata.methodologyAcronyms = rawAcronyms
    .map((item) => ({
      acronym: toString(item?.acronym),
      description: toString(item?.description)
    }))
    .filter((item) => item.acronym || item.description)

  const rawSamplesSource = metadata.samples ?? source.samples
  const sampleList = Array.isArray(rawSamplesSource) ? rawSamplesSource : []
  const rawSamples = rawSamplesSource && typeof rawSamplesSource === 'object' && !Array.isArray(rawSamplesSource)
    ? rawSamplesSource
    : {}

  const sampleTypes = toArray(rawSamples.sampletype ?? rawSamples.sampleType ?? metadata.sampleType ?? source.sampleType)
    .map((item) => toString(item))
    .filter(Boolean)
  if (sampleTypes.length) normalizedMetadata.sampleType = sampleTypes

  const dates = toArray(metadata.sampleDate ?? source.sampleDate ?? rawSamples.sampleDate)
    .map((item) => toString(item))
    .filter(Boolean)
  sampleList.forEach((item) => {
    if (item?.sampleDate) dates.push(toString(item.sampleDate))
  })

  const periods = toArray(metadata.samplePeriods ?? source.samplePeriods)
    .map((item) => ({ start: toString(item?.start), end: toString(item?.end) }))
    .filter((item) => item.start || item.end)
  sampleList.forEach((item) => {
    if (item?.sampleStartDate || item?.sampleEndDate) {
      periods.push({ start: toString(item.sampleStartDate), end: toString(item.sampleEndDate) })
    }
  })
  const legacyStart = toString(rawSamples.sampleStartDate ?? rawSamples.samplePeriodStart ?? metadata.samplePeriodStart ?? source.samplePeriodStart)
  const legacyEnd = toString(rawSamples.sampleEndDate ?? rawSamples.samplePeriodEnd ?? metadata.samplePeriodEnd ?? source.samplePeriodEnd)
  if (legacyStart || legacyEnd) periods.push({ start: legacyStart, end: legacyEnd })

  if (dates.length) normalizedMetadata.sampleDate = dates
  else delete normalizedMetadata.sampleDate
  if (periods.length) normalizedMetadata.samplePeriods = periods
  else delete normalizedMetadata.samplePeriods
  if (!normalizedMetadata.sampleDateType || !['date', 'period'].includes(normalizedMetadata.sampleDateType)) {
    normalizedMetadata.sampleDateType = periods.length && !dates.length ? 'period' : 'date'
  }

  const rawIdentifiers = toArray(metadata.identifiers ?? source.identifiers)
  rawIdentifiers.forEach((identifier) => {
    const type = toString(identifier?.type).toLowerCase()
    const value = toString(identifier?.value)
    if (!value) return
    if (type === 'igsn' && !normalizedMetadata.igsn) normalizedMetadata.igsn = value
    if (type === 'swhid' && !normalizedMetadata.swhid) normalizedMetadata.swhid = value
    if (type === 'raid' && !normalizedMetadata.RAiD) normalizedMetadata.RAiD = value
    if (type === 'pidinst' && !normalizedMetadata.pidinst) normalizedMetadata.pidinst = value
    if (type === 'grantid' && !normalizedMetadata.grantid) normalizedMetadata.grantid = value
  })

  const rawAuthors = toArray(metadata.authors ?? source.authors ?? metadata.author ?? source.author)
  const rawInstitutions = toArray(metadata.institutions ?? source.institutions)
  normalizedMetadata.authors = rawAuthors.map((author, index) => {
    if (typeof author === 'string') {
      return {
        firstname: '',
        lastname: toString(author),
        email: '',
        orcid: '',
        institution: toEntity(rawInstitutions[index])
      }
    }

    return {
      firstname: toString(author?.firstname),
      lastname: toString(author?.lastname),
      email: toString(author?.email),
      orcid: toString(author?.orcid),
      institution: toEntity(author?.institution || rawInstitutions[index])
    }
  }).filter((author) => author.firstname || author.lastname || author.email || author.orcid || author.institution)

  normalizedMetadata.contributors = toArray(metadata.contributors ?? source.contributors).map((person) => ({
    firstname: toString(person?.firstname),
    lastname: toString(person?.lastname),
    email: toString(person?.email),
    orcid: toString(person?.orcid),
    institution: toEntity(person?.institution)
  })).filter((person) => person.firstname || person.lastname || person.email || person.orcid || person.institution)

  const categorySource = metadata.category ?? source.category ?? metadata.scientificDomain ?? source.scientificDomain ?? metadata.scientificDomains ?? source.scientificDomains
  const categories = toArray(categorySource).filter((item) => item !== null && item !== undefined && String(item).trim() !== '')
  if (categories.length > 0) {
    normalizedMetadata.category = categories
  }

  if (metadata.citationDoi !== undefined || source.citationDoi !== undefined || source.citationdoi !== undefined) {
    normalizedMetadata.citationDoi = normalizeCitationDoiList(metadata.citationDoi ?? source.citationDoi ?? source.citationdoi)
  }

  if (metadata.additionalFields && Array.isArray(metadata.additionalFields)) {
    normalizedMetadata.additionalFields = metadata.additionalFields
  }

  if (metadata.files && Array.isArray(metadata.files)) {
    normalizedMetadata.files = metadata.files
  }

  return Object.assign({}, source, {
    metadata: normalizedMetadata,
    categories: normalizedMetadata.category || source.categories || [],
    citationDoi: normalizedMetadata.citationDoi || source.citationDoi || source.citationdoi || []
  })
}

// Recursively removes empty values: null, undefined, blank strings,
// empty arrays and empty objects. Keeps 0 and false.
const prune = (value) => {
  if (value === null || value === undefined) return undefined

  if (typeof value === 'string') {
    const trimmed = value.trim()
    return trimmed === '' ? undefined : trimmed
  }

  if (Array.isArray(value)) {
    const cleaned = value.map(prune).filter((v) => v !== undefined)
    return cleaned.length ? cleaned : undefined
  }

  if (typeof value === 'object') {
    const cleaned = {}
    for (const [k, v] of Object.entries(value)) {
      const pv = prune(v)
      if (pv !== undefined) cleaned[k] = pv
    }
    return Object.keys(cleaned).length ? cleaned : undefined
  }

  return value
}

const toArray = (v) => (Array.isArray(v) ? v : v == null || v === '' ? [] : [v])

// Accepts either {name, ror} or a plain string (fallback used by processMetadata on errors)
const toOrg = (v) => {
  if (!v) return undefined
  if (typeof v === 'string') return { name: v }
  return { name: v.name, ror: v.ror }
}

/**
 * Builds the JSON template export from the view-model metadata (output of processMetadata).
 * It only contains the fields read back by normalizeTemplateMetadata/mergeDataset,
 * so an exported file can be re-imported as a template without loss.
 * `dataset.metadata` (raw metadata) provides the values processMetadata reshapes.
 * Empty strings, empty arrays and empty objects are never included.
 */
export const buildCleanExport = (metadata, dataset = {}) => {
  const m = metadata || {}
  const raw = (dataset && dataset.metadata) || {}

  const authors = toArray(m.author).map((a) => ({
    firstname: a?.firstname,
    lastname: a?.lastname,
    orcid: a?.orcid,
    institution: toOrg(a?.institution)?.name
  }))

  const identifiers = toArray(m.identifiers).map((i) => ({
    type: i?.type,
    value: i?.value
  }))

  const sampleTypes = toArray(raw.sampleType ?? m.sampleType)
  const sampleDates = toArray(raw.sampleDate)
  const samplePeriods = toArray(raw.samplePeriods).map((p) => ({ start: p?.start, end: p?.end }))

  const out = {
    title: m.title,
    subtitle: m.subtitle,
    project: m.project,
    description: m.description,
    language: m.language,
    license: m.license,
    accessType: m.accessType,
    embargoDate: m.embargoDate,
    publisher: toOrg(m.publisher)?.name,

    authors,
    contributors: toArray(m.contributors).map((person) => ({
      firstname: person?.firstname,
      lastname: person?.lastname,
      orcid: person?.orcid,
      institution: toOrg(person?.institution)?.name
    })),
    keywords: toArray(m.keywords),
    scientificDomain: toArray(m.scientificDomain),
    fundings: toArray(m.fundings).map((f) => toOrg(f)?.name),
    identifiers,
    citationDoi: toArray(raw.citationDoi ?? m.citationDoi),

    methodologyKeywords: toArray(m.methodology).map((x) => ({
      keyword: x?.keyword,
      description: x?.description
    })),
    methodologyAcronyms: toArray(m.acronyms).map((x) => ({
      acronym: x?.acronym,
      description: x?.description
    })),

    measurements: toArray(m.measurements).map((x) => ({
      nature: x?.nature,
      abbreviation: x?.abbreviation,
      unit: x?.unit
    })),

    sampleType: sampleTypes,
    sampleDateType: raw.sampleDateType,
    sampleDate: sampleDates,
    samplePeriods,
    samplingPoints: toArray(raw.samplingPoints).map((sp) => ({
      name: sp?.name,
      coordinateSystem: sp?.coordinateSystem,
      abbreviation: sp?.abbreviation,
      longitude: sp?.longitude,
      latitude: sp?.latitude,
      elevation: sp?.elevation,
      description: sp?.description
    })),

    additionalFields: toArray(m.additionalFields).map((f) => ({
      name: f?.name,
      value: f?.value
    }))
  }

  return prune(out) || {}
}
