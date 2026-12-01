// Returns the user-specific key for search history
function getUserSearchHistoryKey() {
  try {
    // Try to get user id from Pinia store (if available)
    const authStore = JSON.parse(localStorage.getItem('pinia-auth'))
    const userId = authStore?.user?.id
    if (userId) return `ordar_search_history_${userId}`
    // Fallback to anonymous token
    const anonToken = localStorage.getItem('ordar_anonymous_token')
    if (anonToken) return `ordar_search_history_${anonToken}`
  } catch (e) {}
  return 'ordar_search_history_default'
}

const MAX_SEARCH_HISTORY = 20

const normalizeHistoryEntry = (entry) => {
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


const readRawHistory = () => {
  try {
    const key = getUserSearchHistoryKey()
    const raw = localStorage.getItem(key)
    if (!raw) return []
    const parsed = JSON.parse(raw)
    return Array.isArray(parsed) ? parsed : []
  } catch (error) {
    console.error('Failed to read search history from localStorage', error)
    return []
  }
}

const writeRawHistory = (entries) => {
  try {
    const key = getUserSearchHistoryKey()
    localStorage.setItem(key, JSON.stringify(entries))
  } catch (error) {
    console.error('Failed to write search history to localStorage', error)
  }
}

export const getSearchHistory = () => {
  return readRawHistory()
    .map((entry) => normalizeHistoryEntry(entry))
    .filter(Boolean)
}

export const addSearchHistoryEntry = (entry) => {
  const normalized = normalizeHistoryEntry(entry)
  if (!normalized) return getSearchHistory()

  // Only write if the enty doesn't already exist (base on content, not id)
  const existing = getSearchHistory().find((e) =>
    e.searchType === normalized.searchType &&
    e.query === normalized.query &&
    JSON.stringify(e.filters) === JSON.stringify(normalized.filters)
  )
  if (!existing){
    const updated = [normalized, ...getSearchHistory()].slice(0, MAX_SEARCH_HISTORY)
    writeRawHistory(updated)
    return updated
  }
  else { // If the same search already exists, move it to the top of the history
    const filtered = getSearchHistory().filter((e) => e.id !== existing.id)
    const updated = [existing, ...filtered].slice(0, MAX_SEARCH_HISTORY)
    writeRawHistory(updated)
    return updated
  }
}

export const getSearchHistoryEntryById = (id) => {
  const normalizedId = String(id || '').trim()
  if (!normalizedId) return null
  return getSearchHistory().find((entry) => entry.id === normalizedId) || null
}

export const clearSearchHistory = () => {
  writeRawHistory([])
}

