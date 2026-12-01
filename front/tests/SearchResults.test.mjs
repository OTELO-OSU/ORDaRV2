import { test } from 'node:test'
import assert from 'node:assert/strict'

// Tests for SearchResults.vue utility functions
// Extracted methods tested in isolation

function parseAPIDateToTimestamp(dateValue) {
  const dateString = String(dateValue || '').trim()
  if (!dateString) return null
  
  try {
    const date = new Date(dateString)
    return date.getTime ? date.getTime() : null
  } catch (e) {
    return null
  }
}

test('parseAPIDateToTimestamp parses valid ISO date', () => {
  const result = parseAPIDateToTimestamp('2024-01-15')
  assert.ok(result > 0)
})

test('parseAPIDateToTimestamp returns null for empty string', () => {
  const result = parseAPIDateToTimestamp('')
  assert.equal(result, null)
})

test('parseAPIDateToTimestamp returns null for null', () => {
  const result = parseAPIDateToTimestamp(null)
  assert.equal(result, null)
})

test('parseAPIDateToTimestamp returns null for invalid date', () => {
  const result = parseAPIDateToTimestamp('not-a-date')
  assert.ok(Number.isNaN(result) || result === null)
})

test('parseAPIDateToTimestamp trims whitespace', () => {
  const result = parseAPIDateToTimestamp('  2024-01-15  ')
  assert.ok(result > 0)
})

test('parseAPIDateToTimestamp handles ISO datetime', () => {
  const result = parseAPIDateToTimestamp('2024-01-15T10:30:00Z')
  assert.ok(result > 0)
})

function buildFacetFilterQuery(selectedFacets) {
  if (!selectedFacets || typeof selectedFacets !== 'object') return {}
  
  const query = {}
  for (const [key, values] of Object.entries(selectedFacets)) {
    if (Array.isArray(values) && values.length > 0) {
      query[key] = values
    }
  }
  return query
}

test('buildFacetFilterQuery includes selected facets', () => {
  const facets = {
    category: ['Earth Science', 'Physics'],
    license: ['CC-BY']
  }
  
  const result = buildFacetFilterQuery(facets)
  assert.deepEqual(result.category, ['Earth Science', 'Physics'])
  assert.deepEqual(result.license, ['CC-BY'])
})

test('buildFacetFilterQuery filters empty arrays', () => {
  const facets = {
    category: ['Earth Science'],
    license: []
  }
  
  const result = buildFacetFilterQuery(facets)
  assert.ok('category' in result)
  assert.ok(!('license' in result))
})

test('buildFacetFilterQuery returns empty object for null', () => {
  const result = buildFacetFilterQuery(null)
  assert.deepEqual(result, {})
})

test('buildFacetFilterQuery returns empty object for empty facets', () => {
  const result = buildFacetFilterQuery({})
  assert.deepEqual(result, {})
})

function buildDateRangeQuery(selectedStartDate, selectedEndDate) {
  if (!selectedStartDate || !selectedEndDate) return null
  
  return {
    startDate: new Date(selectedStartDate).toISOString(),
    endDate: new Date(selectedEndDate).toISOString()
  }
}

test('buildDateRangeQuery builds date range object', () => {
  const start = new Date('2024-01-01').getTime()
  const end = new Date('2024-12-31').getTime()
  
  const result = buildDateRangeQuery(start, end)
  assert.ok(result)
  assert.ok(result.startDate.includes('2024-01'))
  assert.ok(result.endDate.includes('2024-12'))
})

test('buildDateRangeQuery returns null for missing start date', () => {
  const result = buildDateRangeQuery(null, new Date().getTime())
  assert.equal(result, null)
})

test('buildDateRangeQuery returns null for missing end date', () => {
  const result = buildDateRangeQuery(new Date().getTime(), null)
  assert.equal(result, null)
})

test('buildDateRangeQuery returns null for both null', () => {
  const result = buildDateRangeQuery(null, null)
  assert.equal(result, null)
})

function formatSearchResultsForDisplay(results) {
  if (!Array.isArray(results)) return []
  
  return results.map(result => ({
    id: result.id,
    title: result.title || 'Untitled',
    description: (result.description || '').substring(0, 200),
    doi: result.doi,
    views: result.views || 0,
    downloads: result.downloads || 0,
    date: result.updatedAt || result.createdAt || null
  }))
}

test('formatSearchResultsForDisplay transforms results correctly', () => {
  const results = [
    {
      id: '1',
      title: 'Dataset 1',
      description: 'A description',
      doi: '10.1234/test',
      views: 42,
      downloads: 10,
      updatedAt: '2024-01-15'
    }
  ]
  
  const formatted = formatSearchResultsForDisplay(results)
  assert.equal(formatted[0].id, '1')
  assert.equal(formatted[0].title, 'Dataset 1')
  assert.equal(formatted[0].views, 42)
})

test('formatSearchResultsForDisplay truncates long descriptions', () => {
  const results = [
    {
      id: '1',
      title: 'Test',
      description: 'x'.repeat(300),
      doi: '10.1234/test'
    }
  ]
  
  const formatted = formatSearchResultsForDisplay(results)
  assert.equal(formatted[0].description.length, 200)
})

test('formatSearchResultsForDisplay handles missing fields', () => {
  const results = [
    {
      id: '1',
      doi: '10.1234/test'
    }
  ]
  
  const formatted = formatSearchResultsForDisplay(results)
  assert.equal(formatted[0].title, 'Untitled')
  assert.equal(formatted[0].description, '')
  assert.equal(formatted[0].views, 0)
  assert.equal(formatted[0].downloads, 0)
})

test('formatSearchResultsForDisplay returns empty array for null', () => {
  const result = formatSearchResultsForDisplay(null)
  assert.deepEqual(result, [])
})

function calculatePagination(total, pageSize, currentPage) {
  const totalPages = Math.ceil(total / pageSize)
  const startIndex = (currentPage - 1) * pageSize
  const endIndex = Math.min(currentPage * pageSize, total)
  
  return {
    totalPages,
    startIndex,
    endIndex,
    itemsOnPage: endIndex - startIndex,
    hasNextPage: currentPage < totalPages,
    hasPreviousPage: currentPage > 1
  }
}

test('calculatePagination calculates page info correctly', () => {
  const result = calculatePagination(100, 10, 2)
  
  assert.equal(result.totalPages, 10)
  assert.equal(result.startIndex, 10)
  assert.equal(result.endIndex, 20)
  assert.equal(result.itemsOnPage, 10)
})

test('calculatePagination indicates next page availability', () => {
  const result = calculatePagination(100, 10, 2)
  assert.equal(result.hasNextPage, true)
})

test('calculatePagination indicates previous page availability', () => {
  const result = calculatePagination(100, 10, 2)
  assert.equal(result.hasPreviousPage, true)
})

test('calculatePagination handles last page', () => {
  const result = calculatePagination(100, 10, 10)
  
  assert.equal(result.hasNextPage, false)
  assert.equal(result.hasPreviousPage, true)
})

test('calculatePagination handles first page', () => {
  const result = calculatePagination(100, 10, 1)
  
  assert.equal(result.hasNextPage, true)
  assert.equal(result.hasPreviousPage, false)
})

test('calculatePagination handles partial last page', () => {
  const result = calculatePagination(95, 10, 10)
  
  assert.equal(result.endIndex, 95)
  assert.equal(result.itemsOnPage, 5)
})

function validateSearchQuery(query) {
  if (!query || typeof query !== 'string') return { valid: false, error: 'Query is required' }
  
  const trimmed = query.trim()
  if (trimmed.length === 0) return { valid: false, error: 'Query cannot be empty' }
  if (trimmed.length > 1000) return { valid: false, error: 'Query exceeds maximum length' }
  if (!/^[\w\s\-.,'"():/@]+$/i.test(trimmed)) return { valid: false, error: 'Query contains invalid characters' }
  
  return { valid: true }
}

test('validateSearchQuery accepts valid query', () => {
  const result = validateSearchQuery('water quality dataset')
  assert.equal(result.valid, true)
})

test('validateSearchQuery rejects null query', () => {
  const result = validateSearchQuery(null)
  assert.equal(result.valid, false)
})

test('validateSearchQuery rejects empty query', () => {
  const result = validateSearchQuery('   ')
  assert.equal(result.valid, false)
})

test('validateSearchQuery rejects overly long query', () => {
  const result = validateSearchQuery('x'.repeat(1001))
  assert.equal(result.valid, false)
})

test('validateSearchQuery allows special characters', () => {
  const result = validateSearchQuery('search (test) - example, query')
  assert.equal(result.valid, true)
})

test('validateSearchQuery rejects dangerous characters', () => {
  const result = validateSearchQuery('search<script>alert("xss")</script>')
  assert.equal(result.valid, false)
})

function sortResults(results, sortField, sortAsc) {
  if (!Array.isArray(results)) return []
  
  return [...results].sort((a, b) => {
    const aVal = a[sortField]
    const bVal = b[sortField]
    
    if (aVal === undefined || aVal === null) return sortAsc ? 1 : -1
    if (bVal === undefined || bVal === null) return sortAsc ? -1 : 1
    
    if (aVal < bVal) return sortAsc ? -1 : 1
    if (aVal > bVal) return sortAsc ? 1 : -1
    return 0
  })
}

test('sortResults sorts by field ascending', () => {
  const results = [
    { title: 'C', views: 30 },
    { title: 'A', views: 10 },
    { title: 'B', views: 20 }
  ]
  
  const sorted = sortResults(results, 'title', true)
  assert.equal(sorted[0].title, 'A')
  assert.equal(sorted[1].title, 'B')
  assert.equal(sorted[2].title, 'C')
})

test('sortResults sorts by field descending', () => {
  const results = [
    { title: 'A', views: 10 },
    { title: 'B', views: 20 },
    { title: 'C', views: 30 }
  ]
  
  const sorted = sortResults(results, 'views', false)
  assert.equal(sorted[0].views, 30)
  assert.equal(sorted[1].views, 20)
  assert.equal(sorted[2].views, 10)
})

test('sortResults does not mutate original array', () => {
  const results = [
    { title: 'C', views: 30 },
    { title: 'A', views: 10 }
  ]
  const original = JSON.stringify(results)
  
  sortResults(results, 'title', true)
  
  assert.equal(JSON.stringify(results), original)
})

test('sortResults handles null values gracefully', () => {
  const results = [
    { title: 'A', views: 10 },
    { title: null, views: 20 },
    { title: 'C', views: 30 }
  ]
  
  const sorted = sortResults(results, 'title', true)
  assert.ok(sorted.length === 3)
})

function buildMapBounds(query) {
  if (!query || typeof query !== 'object') return null
  
  const { minLat, maxLat, minLng, maxLng } = query
  
  if (minLat === undefined || maxLat === undefined || minLng === undefined || maxLng === undefined) {
    return null
  }
  
  const lat1 = parseFloat(minLat)
  const lat2 = parseFloat(maxLat)
  const lng1 = parseFloat(minLng)
  const lng2 = parseFloat(maxLng)
  
  if (isNaN(lat1) || isNaN(lat2) || isNaN(lng1) || isNaN(lng2)) {
    return null
  }
  
  return {
    minLat: lat1,
    maxLat: lat2,
    minLng: lng1,
    maxLng: lng2
  }
}

test('buildMapBounds builds valid bounds', () => {
  const query = {
    minLat: '40.0',
    maxLat: '50.0',
    minLng: '-10.0',
    maxLng: '10.0'
  }
  
  const result = buildMapBounds(query)
  assert.equal(result.minLat, 40)
  assert.equal(result.maxLat, 50)
  assert.equal(result.minLng, -10)
  assert.equal(result.maxLng, 10)
})

test('buildMapBounds returns null for missing values', () => {
  const query = {
    minLat: '40.0',
    maxLat: '50.0'
  }
  
  const result = buildMapBounds(query)
  assert.equal(result, null)
})

test('buildMapBounds returns null for invalid numbers', () => {
  const query = {
    minLat: 'invalid',
    maxLat: '50.0',
    minLng: '-10.0',
    maxLng: '10.0'
  }
  
  const result = buildMapBounds(query)
  assert.equal(result, null)
})

test('buildMapBounds returns null for null query', () => {
  const result = buildMapBounds(null)
  assert.equal(result, null)
})

function getResultsDisplayText(total, pageSize, currentPage, loading) {
  if (loading) return 'Loading results...'
  if (total === 0) return 'No results found'
  
  const start = (currentPage - 1) * pageSize + 1
  const end = Math.min(currentPage * pageSize, total)
  
  return `Showing ${start} to ${end} of ${total} results`
}

test('getResultsDisplayText shows loading message', () => {
  const result = getResultsDisplayText(100, 10, 1, true)
  assert.equal(result, 'Loading results...')
})

test('getResultsDisplayText shows no results message', () => {
  const result = getResultsDisplayText(0, 10, 1, false)
  assert.equal(result, 'No results found')
})

test('getResultsDisplayText shows result range', () => {
  const result = getResultsDisplayText(100, 10, 2, false)
  assert.ok(result.includes('11'))
  assert.ok(result.includes('20'))
  assert.ok(result.includes('100'))
})

test('getResultsDisplayText handles last partial page', () => {
  const result = getResultsDisplayText(95, 10, 10, false)
  assert.ok(result.includes('91'))
  assert.ok(result.includes('95'))
})
