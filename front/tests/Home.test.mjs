import { test } from 'node:test'
import assert from 'node:assert/strict'

// Tests for Home.vue utility functions
// Extracted methods tested in isolation without Vue runtime

function getQueryForTab(tabName, state) {
  if (tabName === 'author') {
    return String(state.authorAutocompleteSearch || state.authorSearchQuery || '').trim()
  }

  if (tabName === 'dataset') {
    return String(state.autocompleteSearch || state.datasetSearchQuery || '').trim()
  }

  return ''
}

test('getQueryForTab returns author search query', () => {
  const state = {
    authorAutocompleteSearch: 'John Doe',
    authorSearchQuery: '',
    autocompleteSearch: '',
    datasetSearchQuery: ''
  }
  
  const result = getQueryForTab('author', state)
  assert.equal(result, 'John Doe')
})

test('getQueryForTab falls back to authorSearchQuery', () => {
  const state = {
    authorAutocompleteSearch: '',
    authorSearchQuery: 'Jane Smith',
    autocompleteSearch: '',
    datasetSearchQuery: ''
  }
  
  const result = getQueryForTab('author', state)
  assert.equal(result, 'Jane Smith')
})

test('getQueryForTab returns dataset search query', () => {
  const state = {
    authorAutocompleteSearch: '',
    authorSearchQuery: '',
    autocompleteSearch: 'water quality',
    datasetSearchQuery: ''
  }
  
  const result = getQueryForTab('dataset', state)
  assert.equal(result, 'water quality')
})

test('getQueryForTab trims whitespace', () => {
  const state = {
    authorAutocompleteSearch: '  spaced query  ',
    authorSearchQuery: '',
    autocompleteSearch: '',
    datasetSearchQuery: ''
  }
  
  const result = getQueryForTab('author', state)
  assert.equal(result, 'spaced query')
})

test('getQueryForTab returns empty string for invalid tab', () => {
  const state = {
    authorAutocompleteSearch: 'author query',
    autocompleteSearch: 'dataset query'
  }
  
  const result = getQueryForTab('invalid', state)
  assert.equal(result, '')
})

function setGlobalSearchQuery(currentValue, newValue) {
  return String(newValue || '')
}

test('setGlobalSearchQuery sets value correctly', () => {
  const result = setGlobalSearchQuery('', 'new query')
  assert.equal(result, 'new query')
})

test('setGlobalSearchQuery handles null', () => {
  const result = setGlobalSearchQuery('old', null)
  assert.equal(result, '')
})

test('setGlobalSearchQuery handles undefined', () => {
  const result = setGlobalSearchQuery('old', undefined)
  assert.equal(result, '')
})

function cacheGlobalQueryFromTab(tabName) {
  if (!['dataset', 'author'].includes(tabName)) return false
  return true
}

test('cacheGlobalQueryFromTab allows dataset tab', () => {
  const result = cacheGlobalQueryFromTab('dataset')
  assert.equal(result, true)
})

test('cacheGlobalQueryFromTab allows author tab', () => {
  const result = cacheGlobalQueryFromTab('author')
  assert.equal(result, true)
})

test('cacheGlobalQueryFromTab rejects invalid tab', () => {
  const result = cacheGlobalQueryFromTab('invalid')
  assert.equal(result, false)
})

test('cacheGlobalQueryFromTab rejects null tab', () => {
  const result = cacheGlobalQueryFromTab(null)
  assert.equal(result, false)
})

function applyGlobalQueryToTab(tabName, globalQuery) {
  if (!['dataset', 'author'].includes(tabName)) return null
  return String(globalQuery || '')
}

test('applyGlobalQueryToTab processes dataset tab', () => {
  const result = applyGlobalQueryToTab('dataset', 'query text')
  assert.equal(result, 'query text')
})

test('applyGlobalQueryToTab processes author tab', () => {
  const result = applyGlobalQueryToTab('author', 'author name')
  assert.equal(result, 'author name')
})

test('applyGlobalQueryToTab rejects invalid tab', () => {
  const result = applyGlobalQueryToTab('invalid', 'query')
  assert.equal(result, null)
})

function getDatasetPopupOptions(isMobile) {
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
}

test('getDatasetPopupOptions returns mobile sizes for mobile', () => {
  const result = getDatasetPopupOptions(true)
  
  assert.equal(result.maxWidth, 280)
  assert.equal(result.minWidth, 160)
  assert.equal(result.maxHeight, 170)
})

test('getDatasetPopupOptions returns desktop sizes for desktop', () => {
  const result = getDatasetPopupOptions(false)
  
  assert.equal(result.maxWidth, 340)
  assert.equal(result.minWidth, 220)
  assert.equal(result.maxHeight, 220)
})

test('getDatasetPopupOptions has required properties', () => {
  const result = getDatasetPopupOptions(true)
  
  assert.ok(result.keepInView)
  assert.ok(result.autoPan)
  assert.deepEqual(result.autoPanPaddingTopLeft, [16, 16])
  assert.deepEqual(result.autoPanPaddingBottomRight, [16, 16])
  assert.equal(result.className, 'dataset-marker-popup')
})

function buildDatasetPopupContent(dataset) {
  if (!dataset) return ''
  
  const title = dataset?.title || 'Untitled dataset'
  const description = dataset?.description || 'No description provided.'
  const doi = dataset?.doi || '#'
  
  return `<div class="dataset-popup"><div class="dataset-popup__title">${title}</div><div class="dataset-popup__text">${description}</div><a class="dataset-popup__action" href="/data/show/${doi}">View dataset</a></div>`
}

test('buildDatasetPopupContent includes title', () => {
  const dataset = {
    title: 'Test Dataset',
    description: 'A test',
    doi: '10.1234/test'
  }
  
  const result = buildDatasetPopupContent(dataset)
  assert.ok(result.includes('Test Dataset'))
})

test('buildDatasetPopupContent includes description', () => {
  const dataset = {
    title: 'Test',
    description: 'Test description',
    doi: '10.1234/test'
  }
  
  const result = buildDatasetPopupContent(dataset)
  assert.ok(result.includes('Test description'))
})

test('buildDatasetPopupContent includes DOI link', () => {
  const dataset = {
    title: 'Test',
    description: 'Desc',
    doi: '10.1234/example'
  }
  
  const result = buildDatasetPopupContent(dataset)
  assert.ok(result.includes('/data/show/10.1234/example'))
})

test('buildDatasetPopupContent uses defaults for missing data', () => {
  const dataset = {
    title: '',
    description: '',
    doi: ''
  }
  
  const result = buildDatasetPopupContent(dataset)
  assert.ok(result.includes('Untitled dataset'))
  assert.ok(result.includes('No description provided.'))
  assert.ok(result.includes('/data/show/#'))
})

test('buildDatasetPopupContent handles null dataset', () => {
  const result = buildDatasetPopupContent(null)
  assert.equal(result, '')
})

function formatHistoryDate(value) {
  if (!value) return '-'
  
  try {
    const date = new Date(value)
    if (Number.isNaN(date.getTime())) return '-'
    return date.toLocaleString()
  } catch (e) {
    return '-'
  }
}

test('formatHistoryDate formats valid date', () => {
  const result = formatHistoryDate('2024-01-15')
  assert.ok(result !== '-')
  assert.ok(result.includes('2024') || result.includes('15'))
})

test('formatHistoryDate returns dash for null', () => {
  assert.equal(formatHistoryDate(null), '-')
})

test('formatHistoryDate returns dash for undefined', () => {
  assert.equal(formatHistoryDate(undefined), '-')
})

test('formatHistoryDate returns dash for invalid date', () => {
  assert.equal(formatHistoryDate('invalid'), '-')
})

test('formatHistoryDate returns dash for empty string', () => {
  assert.equal(formatHistoryDate(''), '-')
})

function prettySearchType(type) {
  const mapping = {
    dataset: 'Dataset search',
    author: 'Author search',
    category: 'Scientific domain search',
    map: 'Location search',
  }
  return mapping[String(type || '').toLowerCase()] || String(type || 'dataset')
}

test('prettySearchType returns dataset label', () => {
  assert.equal(prettySearchType('dataset'), 'Dataset search')
})

test('prettySearchType returns author label', () => {
  assert.equal(prettySearchType('author'), 'Author search')
})

test('prettySearchType returns category label', () => {
  assert.equal(prettySearchType('category'), 'Scientific domain search')
})

test('prettySearchType returns map label', () => {
  assert.equal(prettySearchType('map'), 'Location search')
})

test('prettySearchType handles case-insensitivity', () => {
  assert.equal(prettySearchType('DATASET'), 'Dataset search')
  assert.equal(prettySearchType('Author'), 'Author search')
})

test('prettySearchType defaults to dataset', () => {
  assert.equal(prettySearchType(null), 'dataset')
  assert.equal(prettySearchType(undefined), 'dataset')
  assert.equal(prettySearchType(''), 'dataset')
})

test('prettySearchType returns unknown types as-is', () => {
  assert.equal(prettySearchType('unknown'), 'unknown')
  assert.equal(prettySearchType('custom'), 'custom')
})

function getCurrentSearchType(isMapSearch, routeParams, searchType) {
  if (isMapSearch) return 'map'
  if (routeParams?.category) return 'category'
  return searchType || 'dataset'
}

test('getCurrentSearchType returns map for map search', () => {
  const result = getCurrentSearchType(true, {}, 'dataset')
  assert.equal(result, 'map')
})

test('getCurrentSearchType returns category for category route', () => {
  const result = getCurrentSearchType(false, { category: 'Earth Science' }, 'dataset')
  assert.equal(result, 'category')
})

test('getCurrentSearchType returns search type as default', () => {
  const result = getCurrentSearchType(false, {}, 'author')
  assert.equal(result, 'author')
})

test('getCurrentSearchType defaults to dataset', () => {
  const result = getCurrentSearchType(false, {}, '')
  assert.equal(result, 'dataset')
})

test('getCurrentSearchType prioritizes map over category', () => {
  const result = getCurrentSearchType(true, { category: 'Earth Science' }, 'author')
  assert.equal(result, 'map')
})

function getCurrentSearchQuery(isMapSearch, routeQuery, routeParams, searchQuery, mapSearchBounds) {
  if (isMapSearch && mapSearchBounds) {
    return `${mapSearchBounds.minLat},${mapSearchBounds.maxLat},${mapSearchBounds.minLng},${mapSearchBounds.maxLng}`
  }
  if (routeParams?.category) {
    return routeParams.category
  }
  return String(routeQuery?.q || searchQuery || '').trim()
}

test('getCurrentSearchQuery returns map bounds for map search', () => {
  const bounds = { minLat: 40, maxLat: 50, minLng: -10, maxLng: 10 }
  const result = getCurrentSearchQuery(true, {}, {}, '', bounds)
  assert.equal(result, '40,50,-10,10')
})

test('getCurrentSearchQuery returns category name', () => {
  const result = getCurrentSearchQuery(false, {}, { category: 'Earth Science' }, '', null)
  assert.equal(result, 'Earth Science')
})

test('getCurrentSearchQuery returns search query from route', () => {
  const result = getCurrentSearchQuery(false, { q: 'water' }, {}, '', null)
  assert.equal(result, 'water')
})

test('getCurrentSearchQuery falls back to searchQuery state', () => {
  const result = getCurrentSearchQuery(false, {}, {}, 'climate change', null)
  assert.equal(result, 'climate change')
})

test('getCurrentSearchQuery trims whitespace', () => {
  const result = getCurrentSearchQuery(false, { q: '  search term  ' }, {}, '', null)
  assert.equal(result, 'search term')
})

function clearAllFilters() {
  return {
    selectedFacets: {},
    selectedDate: null,
    selectedStartDate: null,
    selectedEndDate: null,
    selectedStartSampleDate: null,
    selectedEndSampleDate: null,
  }
}

test('clearAllFilters resets all filter values', () => {
  const result = clearAllFilters()
  
  assert.deepEqual(result.selectedFacets, {})
  assert.equal(result.selectedDate, null)
  assert.equal(result.selectedStartDate, null)
  assert.equal(result.selectedEndDate, null)
})

function applyFiltersFromHistoryEntry(historyEntry) {
  if (!historyEntry || typeof historyEntry !== 'object') {
    return { selectedFacets: {}, dateRange: null, sampleDateRange: null }
  }

  const filters = historyEntry.filters && typeof historyEntry.filters === 'object'
    ? historyEntry.filters
    : null

  if (!filters) {
    return { selectedFacets: {}, dateRange: null, sampleDateRange: null }
  }

  const facets = filters.facets && typeof filters.facets === 'object' ? filters.facets : {}
  const selectedFacets = Object.entries(facets).reduce((acc, [key, values]) => {
    if (Array.isArray(values) && values.length > 0) {
      acc[key] = [...values]
    }
    return acc
  }, {})

  return {
    selectedFacets,
    dateRange: filters.dateRange || null,
    sampleDateRange: filters.sampleDateRange || null
  }
}

test('applyFiltersFromHistoryEntry extracts facets correctly', () => {
  const entry = {
    filters: {
      facets: {
        category: ['Earth Science', 'Physics'],
        license: ['CC-BY']
      }
    }
  }
  
  const result = applyFiltersFromHistoryEntry(entry)
  assert.deepEqual(result.selectedFacets.category, ['Earth Science', 'Physics'])
  assert.deepEqual(result.selectedFacets.license, ['CC-BY'])
})

test('applyFiltersFromHistoryEntry filters empty facet arrays', () => {
  const entry = {
    filters: {
      facets: {
        category: ['Earth Science'],
        license: []
      }
    }
  }
  
  const result = applyFiltersFromHistoryEntry(entry)
  assert.ok('category' in result.selectedFacets)
  assert.ok(!('license' in result.selectedFacets))
})

test('applyFiltersFromHistoryEntry handles null entry', () => {
  const result = applyFiltersFromHistoryEntry(null)
  assert.deepEqual(result.selectedFacets, {})
})

test('applyFiltersFromHistoryEntry handles missing filters', () => {
  const entry = { id: 'test' }
  const result = applyFiltersFromHistoryEntry(entry)
  assert.deepEqual(result.selectedFacets, {})
})

test('applyFiltersFromHistoryEntry preserves date ranges', () => {
  const entry = {
    filters: {
      dateRange: { startDate: '2024-01-01', endDate: '2024-12-31' },
      facets: {}
    }
  }
  
  const result = applyFiltersFromHistoryEntry(entry)
  assert.deepEqual(result.dateRange, { startDate: '2024-01-01', endDate: '2024-12-31' })
})
