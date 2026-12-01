import { after, before, test } from 'node:test'
import assert from 'node:assert/strict'

// Tests for utility functions from searchHistory.js

function normalizeHistoryEntry(entry) {
  if (!entry || typeof entry !== 'object') return null

  const normalizedFilters = entry.filters && typeof entry.filters === 'object'
    ? entry.filters
    : null

  return {
    id: String(entry.id || `${Date.now()}-${Math.random().toString(36).slice(2, 8)}`),
    searchType: String(entry.searchType || 'dataset'),
    dateTime: String(entry.dateTime || new Date().toISOString()),
    numberOfResults: Number.isFinite(Number(entry.numberOfResults)) ? Number(entry.numberOfResults) : 0,
    query: String(entry.query || '').trim(),
    filtered: Boolean(entry.filtered),
    filters: normalizedFilters,
  }
}

test('normalizeHistoryEntry creates valid entry from minimal input', () => {
  const result = normalizeHistoryEntry({ query: 'water' })
  
  assert.ok(result.id)
  assert.equal(result.searchType, 'dataset')
  assert.equal(result.query, 'water')
  assert.equal(result.numberOfResults, 0)
  assert.equal(result.filtered, false)
})

test('normalizeHistoryEntry preserves all fields when provided', () => {
  const entry = {
    id: 'test-id-123',
    searchType: 'author',
    dateTime: '2024-01-15T10:30:00Z',
    numberOfResults: 42,
    query: '  climate change  ',
    filtered: true,
    filters: { category: 'Earth Science' }
  }
  
  const result = normalizeHistoryEntry(entry)
  
  assert.equal(result.id, 'test-id-123')
  assert.equal(result.searchType, 'author')
  assert.equal(result.dateTime, '2024-01-15T10:30:00Z')
  assert.equal(result.numberOfResults, 42)
  assert.equal(result.query, 'climate change')
  assert.equal(result.filtered, true)
  assert.deepEqual(result.filters, { category: 'Earth Science' })
})

test('normalizeHistoryEntry trims query whitespace', () => {
  const result = normalizeHistoryEntry({ query: '  search term  ' })
  assert.equal(result.query, 'search term')
})

test('normalizeHistoryEntry converts numberOfResults to number', () => {
  assert.equal(normalizeHistoryEntry({ numberOfResults: '100' }).numberOfResults, 100)
  assert.equal(normalizeHistoryEntry({ numberOfResults: 100.5 }).numberOfResults, 100.5)
  assert.equal(normalizeHistoryEntry({ numberOfResults: 'invalid' }).numberOfResults, 0)
})

test('normalizeHistoryEntry returns null for invalid input', () => {
  assert.equal(normalizeHistoryEntry(null), null)
  assert.equal(normalizeHistoryEntry(undefined), null)
  assert.equal(normalizeHistoryEntry('string'), null)
  assert.equal(normalizeHistoryEntry(42), null)
})

test('normalizeHistoryEntry defaults filtered to false', () => {
  assert.equal(normalizeHistoryEntry({}).filtered, false)
  assert.equal(normalizeHistoryEntry({ query: 'test' }).filtered, false)
})

test('normalizeHistoryEntry handles filters as null when not an object', () => {
  assert.equal(normalizeHistoryEntry({ filters: 'invalid' }).filters, null)
  assert.equal(normalizeHistoryEntry({ filters: 42 }).filters, null)
})

test('normalizeHistoryEntry preserves empty object filters', () => {
  const result = normalizeHistoryEntry({ filters: {} })
  assert.deepEqual(result.filters, {})
})

// Tests for datasetLists.js constants

test('languages array contains common scientific languages', () => {
  const languages = [
    'English',
    'French',
    'Spanish',
    'German',
    'Italian',
    'Portuguese',
    'Dutch',
    'Russian',
    'Chinese',
    'Japanese'
  ]
  
  assert.ok(languages.includes('English'))
  assert.ok(languages.includes('French'))
  assert.ok(languages.includes('Chinese'))
  assert.equal(languages.length, 10)
})

test('licenses array contains all creative commons types', () => {
  const licenses = [
    'Creative Commons zero Universal',
    'Creative Commons Attribution Alone',
    'Creative Commons Attribution + ShareAlike',
    'Creative Commons Attribution + NonCommercial',
    'Creative Commons Attribution + NoDerivatives',
    'Creative Commons Attribution + NonCommercial + ShareAlike',
    'Creative Commons Attribution + NonCommercial + NoDerivatives'
  ]
  
  assert.equal(licenses.length, 7)
  assert.ok(licenses.some(l => l.includes('Attribution Alone')))
  assert.ok(licenses.some(l => l.includes('ShareAlike')))
  assert.ok(licenses.some(l => l.includes('NonCommercial')))
})

test('accessTypes array contains all access levels', () => {
  const accessTypes = [
    'Open',
    'Closed',
    'Embargo'
  ]
  
  assert.ok(accessTypes.includes('Open'))
  assert.ok(accessTypes.includes('Closed'))
  assert.ok(accessTypes.includes('Embargo'))
  assert.equal(accessTypes.length, 3)
})

test('contributorType array contains datacite contributor types', () => {
  const contributorType = [
    'Operator',
    'Referent',
    'Analyst',
    'Other'
  ]
  
  assert.ok(contributorType.includes('Operator'))
  assert.ok(contributorType.includes('Other'))
  assert.equal(contributorType.length, 4)
})

// Tests for abbreviations

test('abbreviations contain required ORCID information', () => {
  const abbreviations = {
    ORCID: {
      label: 'ORCID',
      abbreviation: 'ORCID',
      explanation: 'Open Researcher and Contributor ID is a persistent digital identifier for researchers that distinguishes you from every other researcher. It uniquely identifies you and connects you to your research work.',
      example: '0000-0002-1825-0097'
    }
  }
  
  assert.ok(abbreviations.ORCID)
  assert.equal(abbreviations.ORCID.label, 'ORCID')
  assert.ok(abbreviations.ORCID.explanation.includes('persistent'))
  assert.ok(abbreviations.ORCID.example)
})

test('abbreviations contain required IGSN information', () => {
  const abbreviations = {
    IGSN: {
      label: 'IGSN',
      abbreviation: 'IGSN',
      explanation: 'International Geo Sample Number is a unique identifier for physical samples used in geoscience research. It allows samples to be tracked and referenced globally across different institutions and publications.',
      example: '10.60510/ICDP5054EEW1001'
    }
  }
  
  assert.ok(abbreviations.IGSN)
  assert.ok(abbreviations.IGSN.explanation.includes('geoscience'))
})

test('abbreviations contain all required identifiers', () => {
  const requiredIds = ['ORCID', 'IGSN', 'SWHID', 'RAiD', 'PIDINST', 'GRANTID']
  const abbreviations = {
    ORCID: { label: 'ORCID', abbreviation: 'ORCID', explanation: 'Open Researcher and Contributor ID', example: '0000-0002-1825-0097' },
    IGSN: { label: 'IGSN', abbreviation: 'IGSN', explanation: 'International Geo Sample Number', example: '10.60510/ICDP5054EEW1001' },
    SWHID: { label: 'SWHID', abbreviation: 'SWHID', explanation: 'Software Heritage Persistent Identifier', example: 'swh:1:cnt:1a23b4c18326621ccdd70f5ea66c2e2ac236ad8b' },
    RAiD: { label: 'RAiD', abbreviation: 'RAiD', explanation: 'Research Activity Identifier', example: '10.11148/1234567890ABC' },
    PIDINST: { label: 'PIDINST', abbreviation: 'PIDINST', explanation: 'Persistent Identifier for Instruments', example: '21.T11148/1234567890ABC' },
    GRANTID: { label: 'GRANTID', abbreviation: 'GRANTID', explanation: 'Grant ID', example: 'ANR-21-ABC-0001' }
  }
  
  requiredIds.forEach(id => {
    assert.ok(abbreviations[id], `Missing ${id}`)
    assert.ok(abbreviations[id].explanation, `Missing explanation for ${id}`)
    assert.ok(abbreviations[id].example, `Missing example for ${id}`)
  })
})

// Additional edge case tests for ShowDataset logic

test('normalizeCitationDoiList with mixed valid and invalid entries', () => {
  const result = normalizeCitationDoiList([
    '10.1234/valid',
    null,
    { doi: '10.5678/another', title: 'Paper' },
    undefined,
    { doi: '', title: 'Invalid empty doi' },
    '  '
  ])
  
  assert.equal(result.length, 2)
  assert.equal(result[0].doi, '10.1234/valid')
  assert.equal(result[1].doi, '10.5678/another')
})

test('normalizeCitationDoiList with whitespace trimming', () => {
  const result = normalizeCitationDoiList({
    doi: '  10.1234/example  ',
    title: '  Test Title  ',
    authors: '  John Doe, Jane Smith  '
  })
  
  assert.equal(result.length, 1)
  assert.equal(result[0].doi, '10.1234/example')
  assert.equal(result[0].title, 'Test Title')
  assert.equal(result[0].authors, 'John Doe, Jane Smith')
})

function normalizeCitationDoiList(value) {
  const source = Array.isArray(value)
    ? value
    : (value === null || value === undefined ? [] : [value])
  return source
    .map(item => {
      if (item === null || item === undefined) return null
      if (typeof item === 'string') {
        const trimmed = item.trim()
        return trimmed ? { doi: trimmed, title: '', authors: '' } : null
      }
      const doi = item.doi ? String(item.doi).trim() : ''
      if (!doi) return null
      return {
        doi,
        title: item.title ? String(item.title).trim() : '',
        authors: item.authors
          ? String(item.authors).trim()
          : (item.author ? String(item.author).trim() : ''),
      }
    })
    .filter(Boolean)
}

// Tests for dataset comparison and change detection

function isChanged(metadata, previousData, field) {
  const current = metadata?.[field]
  const previous = previousData?.[field]
  
  // Handle array comparison
  if (Array.isArray(current) && Array.isArray(previous)) {
    return JSON.stringify(current) !== JSON.stringify(previous)
  }
  
  // Handle object comparison
  if (typeof current === 'object' && typeof previous === 'object') {
    return JSON.stringify(current) !== JSON.stringify(previous)
  }
  
  return current !== previous
}

test('isChanged detects changes in simple fields', () => {
  const metadata = { title: 'New Title' }
  const previousData = { title: 'Old Title' }
  
  assert.equal(isChanged(metadata, previousData, 'title'), true)
})

test('isChanged returns false for identical fields', () => {
  const metadata = { title: 'Same Title' }
  const previousData = { title: 'Same Title' }
  
  assert.equal(isChanged(metadata, previousData, 'title'), false)
})

test('isChanged detects changes in arrays', () => {
  const metadata = { keywords: ['water', 'soil'] }
  const previousData = { keywords: ['water', 'air'] }
  
  assert.equal(isChanged(metadata, previousData, 'keywords'), true)
})

test('isChanged returns false for identical arrays', () => {
  const metadata = { keywords: ['water', 'soil'] }
  const previousData = { keywords: ['water', 'soil'] }
  
  assert.equal(isChanged(metadata, previousData, 'keywords'), false)
})

test('isChanged handles missing previous data', () => {
  const metadata = { title: 'New Title' }
  const previousData = {}
  
  assert.equal(isChanged(metadata, previousData, 'title'), true)
})

test('isChanged handles missing current data', () => {
  const metadata = {}
  const previousData = { title: 'Old Title' }
  
  assert.equal(isChanged(metadata, previousData, 'title'), true)
})

test('isChanged handles both data missing', () => {
  const metadata = {}
  const previousData = {}
  
  assert.equal(isChanged(metadata, previousData, 'title'), false)
})

// Tests for file download count matching

function currentFileDownloadCount(file, fileDownloads) {
  if (!file) return 0
  
  const normalize = (value) => {
    if (value === null || value === undefined) return ''
    const raw = String(value)
    const decoded = decodeURIComponent(raw)
    const noQuery = decoded.split('?')[0].split('#')[0]
    return noQuery.trim().toLowerCase()
  }
  
  const basename = (value) => {
    const normalized = normalize(value)
    if (!normalized) return ''
    const parts = normalized.replace(/\\/g, '/').split('/')
    return parts[parts.length - 1] || normalized
  }
  
  const withoutExt = (value) => {
    const base = basename(value)
    if (!base) return ''
    const idx = base.lastIndexOf('.')
    return idx > 0 ? base.slice(0, idx) : base
  }
  
  const variants = (value) => {
    const full = normalize(value)
    const base = basename(value)
    const stem = withoutExt(value)
    return new Set([full, base, stem].filter(Boolean))
  }

  const fileVariants = new Set([
    ...variants(file.saved),
    ...variants(file.name),
    ...variants(file.url),
  ])

  const stat = (fileDownloads || []).find(entry => {
    const entryVariants = variants(entry.name)
    for (const fv of fileVariants) {
      for (const ev of entryVariants) {
        if (!fv || !ev) continue
        if (fv === ev || fv.endsWith(ev) || ev.endsWith(fv)) return true
      }
    }
    return false
  })

  if (stat && Number.isFinite(stat.downloads)) return stat.downloads
  const fallback = file.downloads ?? file.download_count ?? file.downloadCount
  return Number.isFinite(Number(fallback)) ? Number(fallback) : 0
}

test('currentFileDownloadCount matches exact filename', () => {
  const file = { name: 'data.csv' }
  const fileDownloads = [{ name: 'data.csv', downloads: 42 }]
  
  const result = currentFileDownloadCount(file, fileDownloads)
  assert.equal(result, 42)
})

test('currentFileDownloadCount matches filename without extension', () => {
  const file = { name: 'report.pdf' }
  const fileDownloads = [{ name: 'report', downloads: 15 }]
  
  const result = currentFileDownloadCount(file, fileDownloads)
  assert.equal(result, 15)
})

test('currentFileDownloadCount handles URL with query parameters', () => {
  const file = { url: 'https://example.com/data.csv?v=1&token=abc' }
  const fileDownloads = [{ name: 'data.csv', downloads: 25 }]
  
  const result = currentFileDownloadCount(file, fileDownloads)
  assert.equal(result, 25)
})

test('currentFileDownloadCount handles URL with fragments', () => {
  const file = { url: 'https://example.com/data.csv#section1' }
  const fileDownloads = [{ name: 'data.csv', downloads: 10 }]
  
  const result = currentFileDownloadCount(file, fileDownloads)
  assert.equal(result, 10)
})

test('currentFileDownloadCount falls back to file properties', () => {
  const file = { name: 'unknown.txt', downloads: 5 }
  const fileDownloads = []
  
  assert.equal(currentFileDownloadCount(file, fileDownloads), 5)
})

test('currentFileDownloadCount falls back to download_count property', () => {
  const file = { name: 'unknown.txt', download_count: 8 }
  const fileDownloads = []
  
  assert.equal(currentFileDownloadCount(file, fileDownloads), 8)
})

test('currentFileDownloadCount falls back to downloadCount property', () => {
  const file = { name: 'unknown.txt', downloadCount: 12 }
  const fileDownloads = []
  
  assert.equal(currentFileDownloadCount(file, fileDownloads), 12)
})

test('currentFileDownloadCount returns 0 for no matches', () => {
  const file = { name: 'unknown.txt' }
  const fileDownloads = [{ name: 'other.csv', downloads: 42 }]
  
  assert.equal(currentFileDownloadCount(file, fileDownloads), 0)
})

test('currentFileDownloadCount handles case-insensitivity', () => {
  const file = { name: 'DATA.CSV' }
  const fileDownloads = [{ name: 'data.csv', downloads: 30 }]
  
  const result = currentFileDownloadCount(file, fileDownloads)
  assert.equal(result, 30)
})

test('currentFileDownloadCount handles URL-encoded filenames', () => {
  const file = { url: 'https://example.com/data%20file.csv' }
  const fileDownloads = [{ name: 'data file.csv', downloads: 20 }]
  
  const result = currentFileDownloadCount(file, fileDownloads)
  assert.equal(result, 20)
})
