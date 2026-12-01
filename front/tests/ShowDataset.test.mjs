import { after, before, test } from 'node:test'
import assert from 'node:assert/strict'

// Define utility functions that mirror ShowDataset.vue methods
// These are extracted for testing purposes

function formattedDate(date) {
  if (!date) return '';
  return new Date(date).toLocaleDateString();
}

function findLicenseImg(licenseName, ccbyMap) {
  if (licenseName === 'Creative Commons Attribution Alone') {
    return ccbyMap.CCBY
  }
  if (licenseName === 'Creative Commons Attribution + ShareAlike') {
    return ccbyMap.CCBY_SA
  }
  if (licenseName === 'Creative Commons Attribution + NonCommercial') {
    return ccbyMap.CCBY_NC
  }
  if (licenseName === 'Creative Commons Attribution + NoDerivatives') {
    return ccbyMap.CCBY_ND
  }
  if (licenseName === 'Creative Commons Attribution + NonCommercial + ShareAlike') {
    return ccbyMap.CCBY_NC_SA
  }
  if (licenseName === 'Creative Commons Attribution + NonCommercial + NoDerivatives') {
    return ccbyMap.CCBY_NC_ND
  }
  
  return null
}

function findLicenseLink(licenseName) {
  if (licenseName === 'Creative Commons Attribution Alone') {
    return 'https://creativecommons.org/licenses/by/4.0/'
  }
  if (licenseName === 'Creative Commons Attribution + ShareAlike') {
    return 'https://creativecommons.org/licenses/by-sa/4.0/'
  }
  if (licenseName === 'Creative Commons Attribution + NonCommercial') {
    return 'https://creativecommons.org/licenses/by-nc/4.0/'
  }
  if (licenseName === 'Creative Commons Attribution + NoDerivatives') {
    return 'https://creativecommons.org/licenses/by-nd/4.0/'
  }
  if (licenseName === 'Creative Commons Attribution + NonCommercial + ShareAlike') {
    return 'https://creativecommons.org/licenses/by-nc-sa/4.0/'
  }
  if (licenseName === 'Creative Commons Attribution + NonCommercial + NoDerivatives') {
    return 'https://creativecommons.org/licenses/by-nc-nd/4.0/'
  }
  
  return null
}

function listOf(metadata, previousData, key) {
  const v = metadata?.[key] ?? previousData?.[key]
  return Array.isArray(v) ? v : []
}

function visibleItems(items, listLimit, expandedLists, key) {
  const list = Array.isArray(items) ? items : []
  return expandedLists[key] ? list : list.slice(0, listLimit)
}

function normalizeCitationDoiList(value) {
  const source = Array.isArray(value)
    ? value
    : (value === null || value === undefined ? [] : [value])
  return source
    .map(item => {
      if (item === null || item === undefined) return null
      // Legacy shape: plain string DOI
      if (typeof item === 'string') {
        const trimmed = item.trim()
        return trimmed ? { doi: trimmed, title: '', authors: '' } : null
      }
      // Object shape: { doi, title, author }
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

function visualitionPossible(file) {
  const fileName = typeof file === 'string' ? file : file?.name
  if (!fileName || typeof fileName !== 'string') return false
  return ['png', 'jpg', 'jpeg', 'gif', 'bmp', 'webp','xls', 'xlsx', 'xlsm', 'xlsb', 'pdf', 'txt', 'log', 'md'].includes(fileName.split('.').slice(-1)[0].toLowerCase())
}

function normalizeStatsList(entries) {
  if (Array.isArray(entries)) return entries
  if (!entries) return []
  if (typeof entries === 'object') return Object.values(entries)
  return [entries]
}

function formatStatsEntry(entry) {
  if (entry == null) return ''
  if (typeof entry === 'string' || typeof entry === 'number') return String(entry)
  if (typeof entry === 'object') {
    return entry.email || entry.name || entry.username || entry.user || JSON.stringify(entry)
  }
  return String(entry)
}

function prettyCard(field) {
  if (field === 'citationDOI') return 'Citation DOI'
  if (field === 'accessType') return 'Access Type'
  if (field === 'author') return 'Authors'
  if (field === 'scientificDomain') return 'Scientific Domain'

  return field.charAt(0).toUpperCase() + field.slice(1)
}

function removeFieldFromReview(reviewfield, field) {
  return reviewfield.filter(f => f !== field)
}

function getEffectiveUserId(userId, localStorage) {
  if (userId) return userId
  const key = 'ordar_anonymous_token'
  let token = localStorage.getItem(key)
  if (!token) {
    token = (typeof crypto !== 'undefined' && crypto.randomUUID)
      ? crypto.randomUUID()
      : 'anon-' + Math.random().toString(36).slice(2) + Date.now().toString(36)
    localStorage.setItem(key, token)
  }
  return token
}

// Tests

test('formattedDate returns empty string for null/undefined', () => {
  assert.equal(formattedDate(null), '')
  assert.equal(formattedDate(undefined), '')
})

test('formattedDate formats valid dates correctly', () => {
  const date = new Date('2024-01-15')
  const formatted = formattedDate(date)
  
  assert.ok(formatted.includes('2024') || formatted.includes('15') || formatted.includes('1'))
})

test('findLicenseImg returns correct license image paths', () => {
  const ccbyMap = {
    CCBY: 'ccby.png',
    CCBY_SA: 'ccby_sa.png',
    CCBY_NC: 'ccby_nc.png',
    CCBY_ND: 'ccby_nd.png',
    CCBY_NC_SA: 'ccby_nc_sa.png',
    CCBY_NC_ND: 'ccby_nc_nd.png'
  }
  
  assert.equal(findLicenseImg('Creative Commons Attribution Alone', ccbyMap), 'ccby.png')
  assert.equal(findLicenseImg('Creative Commons Attribution + ShareAlike', ccbyMap), 'ccby_sa.png')
  assert.equal(findLicenseImg('Creative Commons Attribution + NonCommercial', ccbyMap), 'ccby_nc.png')
  assert.equal(findLicenseImg('Creative Commons Attribution + NoDerivatives', ccbyMap), 'ccby_nd.png')
  assert.equal(findLicenseImg('Creative Commons Attribution + NonCommercial + ShareAlike', ccbyMap), 'ccby_nc_sa.png')
  assert.equal(findLicenseImg('Creative Commons Attribution + NonCommercial + NoDerivatives', ccbyMap), 'ccby_nc_nd.png')
  assert.equal(findLicenseImg('Unknown License', ccbyMap), null)
})

test('findLicenseLink returns correct license URLs', () => {
  assert.equal(findLicenseLink('Creative Commons Attribution Alone'), 'https://creativecommons.org/licenses/by/4.0/')
  assert.equal(findLicenseLink('Creative Commons Attribution + ShareAlike'), 'https://creativecommons.org/licenses/by-sa/4.0/')
  assert.equal(findLicenseLink('Creative Commons Attribution + NonCommercial'), 'https://creativecommons.org/licenses/by-nc/4.0/')
  assert.equal(findLicenseLink('Creative Commons Attribution + NoDerivatives'), 'https://creativecommons.org/licenses/by-nd/4.0/')
  assert.equal(findLicenseLink('Creative Commons Attribution + NonCommercial + ShareAlike'), 'https://creativecommons.org/licenses/by-nc-sa/4.0/')
  assert.equal(findLicenseLink('Creative Commons Attribution + NonCommercial + NoDerivatives'), 'https://creativecommons.org/licenses/by-nc-nd/4.0/')
  assert.equal(findLicenseLink('Unknown License'), null)
})

test('listOf returns metadata array for valid keys', () => {
  const metadata = {
    keywords: ['water', 'soil'],
    scientificDomain: ['Earth Science']
  }
  
  assert.deepEqual(listOf(metadata, {}, 'keywords'), ['water', 'soil'])
  assert.deepEqual(listOf(metadata, {}, 'scientificDomain'), ['Earth Science'])
})

test('listOf falls back to previousData when metadata is missing', () => {
  const metadata = {}
  const previousData = {
    keywords: ['old keyword']
  }
  
  assert.deepEqual(listOf(metadata, previousData, 'keywords'), ['old keyword'])
})

test('listOf returns empty array for missing keys', () => {
  const metadata = {}
  const previousData = {}
  
  assert.deepEqual(listOf(metadata, previousData, 'keywords'), [])
  assert.deepEqual(listOf(metadata, previousData, 'nonexistent'), [])
})

test('visibleItems shows limited items by default', () => {
  const items = ['item1', 'item2', 'item3', 'item4', 'item5']
  const visible = visibleItems(items, 3, {}, 'keywords')
  
  assert.equal(visible.length, 3)
  assert.deepEqual(visible, ['item1', 'item2', 'item3'])
})

test('visibleItems shows all items when expanded', () => {
  const items = ['item1', 'item2', 'item3', 'item4', 'item5']
  const expandedLists = { keywords: true }
  const visible = visibleItems(items, 3, expandedLists, 'keywords')
  
  assert.equal(visible.length, 5)
  assert.deepEqual(visible, items)
})

test('normalizeCitationDoiList handles string input', () => {
  const result = normalizeCitationDoiList('10.1234/example')
  assert.equal(result.length, 1)
  assert.equal(result[0].doi, '10.1234/example')
  assert.equal(result[0].title, '')
  assert.equal(result[0].authors, '')
})

test('normalizeCitationDoiList handles array of strings', () => {
  const result = normalizeCitationDoiList(['10.1234/example', '10.5678/test'])
  assert.equal(result.length, 2)
  assert.equal(result[0].doi, '10.1234/example')
  assert.equal(result[1].doi, '10.5678/test')
})

test('normalizeCitationDoiList handles object format with doi, title, authors', () => {
  const result = normalizeCitationDoiList({
    doi: '10.1234/example',
    title: 'Test Paper',
    authors: 'John Doe'
  })
  assert.equal(result.length, 1)
  assert.equal(result[0].doi, '10.1234/example')
  assert.equal(result[0].title, 'Test Paper')
  assert.equal(result[0].authors, 'John Doe')
})

test('normalizeCitationDoiList handles legacy author field', () => {
  const result = normalizeCitationDoiList({
    doi: '10.1234/example',
    author: 'Jane Smith'
  })
  assert.equal(result.length, 1)
  assert.equal(result[0].authors, 'Jane Smith')
})

test('normalizeCitationDoiList filters out null/undefined values', () => {
  const result = normalizeCitationDoiList([null, '10.1234/example', undefined])
  assert.equal(result.length, 1)
  assert.equal(result[0].doi, '10.1234/example')
})

test('normalizeCitationDoiList handles empty input', () => {
  assert.deepEqual(normalizeCitationDoiList(null), [])
  assert.deepEqual(normalizeCitationDoiList(undefined), [])
  assert.deepEqual(normalizeCitationDoiList([]), [])
})

test('visualitionPossible returns true for supported file types', () => {
  assert.equal(visualitionPossible('image.png'), true)
  assert.equal(visualitionPossible('photo.jpg'), true)
  assert.equal(visualitionPossible('data.xlsx'), true)
  assert.equal(visualitionPossible('document.pdf'), true)
  assert.equal(visualitionPossible({ name: 'file.txt' }), true)
  assert.equal(visualitionPossible({ name: 'readme.md' }), true)
})

test('visualitionPossible returns false for unsupported file types', () => {
  assert.equal(visualitionPossible('archive.zip'), false)
  assert.equal(visualitionPossible('video.mp4'), false)
  assert.equal(visualitionPossible('script.py'), false)
  assert.equal(visualitionPossible({ name: null }), false)
  assert.equal(visualitionPossible(null), false)
})

test('normalizeStatsList handles array input', () => {
  const input = ['user1', 'user2', 'user3']
  assert.deepEqual(normalizeStatsList(input), input)
})

test('normalizeStatsList handles object input', () => {
  const input = { key1: 'user1', key2: 'user2' }
  const result = normalizeStatsList(input)
  assert.deepEqual(result, ['user1', 'user2'])
})

test('normalizeStatsList handles null/undefined input', () => {
  assert.deepEqual(normalizeStatsList(null), [])
  assert.deepEqual(normalizeStatsList(undefined), [])
})

test('formatStatsEntry formats string values', () => {
  assert.equal(formatStatsEntry('user@example.com'), 'user@example.com')
  assert.equal(formatStatsEntry(42), '42')
})

test('formatStatsEntry extracts properties from objects', () => {
  assert.equal(formatStatsEntry({ email: 'user@example.com' }), 'user@example.com')
  assert.equal(formatStatsEntry({ name: 'John Doe' }), 'John Doe')
  assert.equal(formatStatsEntry({ username: 'john_doe' }), 'john_doe')
  assert.equal(formatStatsEntry({ user: 'jane_doe' }), 'jane_doe')
})

test('formatStatsEntry handles null/undefined', () => {
  assert.equal(formatStatsEntry(null), '')
  assert.equal(formatStatsEntry(undefined), '')
})

test('prettyCard formats field names for display', () => {
  assert.equal(prettyCard('citationDOI'), 'Citation DOI')
  assert.equal(prettyCard('accessType'), 'Access Type')
  assert.equal(prettyCard('author'), 'Authors')
  assert.equal(prettyCard('scientificDomain'), 'Scientific Domain')
  assert.equal(prettyCard('title'), 'Title')
  assert.equal(prettyCard('description'), 'Description')
})

test('removeFieldFromReview removes field from reviewfield array', () => {
  const reviewfield = ['title', 'description', 'keywords']
  const result = removeFieldFromReview(reviewfield, 'description')
  assert.deepEqual(result, ['title', 'keywords'])
})

test('removeFieldFromReview handles non-existent field', () => {
  const reviewfield = ['title', 'description']
  const result = removeFieldFromReview(reviewfield, 'nonexistent')
  assert.deepEqual(result, ['title', 'description'])
})

test('getEffectiveUserId returns user id when logged in', () => {
  const mockStorage = {
    _data: {},
    getItem(key) { return this._data[key] || null },
    setItem(key, value) { this._data[key] = value }
  }
  
  const userId = getEffectiveUserId('user123', mockStorage)
  assert.equal(userId, 'user123')
})

test('getEffectiveUserId generates anonymous token when not logged in', () => {
  const mockStorage = {
    _data: {},
    getItem(key) { return this._data[key] || null },
    setItem(key, value) { this._data[key] = value }
  }
  
  const token1 = getEffectiveUserId(null, mockStorage)
  assert.ok(token1)
  assert.ok(token1.startsWith('anon-') || token1.includes('-'))
  
  const token2 = getEffectiveUserId(null, mockStorage)
  assert.equal(token1, token2)
})

test('getEffectiveUserId persists anonymous token in localStorage', () => {
  const mockStorage = {
    _data: {},
    getItem(key) { return this._data[key] || null },
    setItem(key, value) { this._data[key] = value }
  }
  
  const token1 = getEffectiveUserId(null, mockStorage)
  const storedToken = mockStorage.getItem('ordar_anonymous_token')
  
  assert.ok(storedToken)
  assert.equal(token1, storedToken)
})
