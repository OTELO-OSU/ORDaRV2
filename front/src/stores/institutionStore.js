import { defineStore } from 'pinia'
import api from '@/client/api'

export const useInstitutionStore = defineStore('institution', {
  state: () => ({
    namesById: {}, // { [id]: name }
    RORById: {}, // { [id]: ROR }
    pending: {},   // { [id]: true }
    categories: null,
    _categoriesPromise: null,
  }),
  actions: {
    /**
     * Fetch institution name by id, with caching and deduplication.
     * Returns a Promise that resolves to the name (or id as fallback) and the ROR.
     */
    async fetchNameById(id, ror) {
      const key = String(id)
      if (!key || key === 'null' || key === 'undefined') return ror ? ['', ''] : ''

      if (this.namesById[key]) {
        return ror ? [this.namesById[key], this.RORById[key] || ''] : this.namesById[key]
      }

      if (this.pending[key]) {
        return new Promise((resolve) => {
          const check = () => {
            if (!this.pending[key]) {
              const name = this.namesById[key] || key
              return resolve(ror ? [name, this.RORById[key] || ''] : name)
            }
            setTimeout(check, 50)
          }
          check()
        })
      }

      this.pending[key] = true
      try {
        const response = await api.get('/api/entity/name', { params: { id } })
        const resolvedName = response?.data?.affiliationName || response?.data?.name || ''
        const resolvedROR = response?.data?.ROR || ''

        if (resolvedName && String(resolvedName).trim()) {
          this.namesById[key] = String(resolvedName).trim()
          if (!ror) {
            return this.namesById[key]
          }
          if (resolvedROR && String(resolvedROR).trim()) {
            this.RORById[key] = String(resolvedROR).trim()
          }
          return [this.namesById[key], this.RORById[key] || '']
        }
      } catch (e) {
        // Optionally log error
      } finally {
        delete this.pending[key]
      }

      // Fallback: id as string
      this.namesById[key] = key
      return ror ? [this.namesById[key], this.RORById[key] || ''] : this.namesById[key]
    },
    
    /**
     * Preload multiple institution names and ror by ids (array of ids)
     */
    async preloadNames(ids) {
      const uniqueIds = Array.from(new Set(ids.map(String))).filter(id => id && id !== 'null' && id !== 'undefined')
      await Promise.all(uniqueIds.map(id => this.fetchNameById(id, true)))
    },
    /**
     * Get cached name synchronously (returns id if not loaded)
     */
    getName(id) {
      const key = String(id)
      return [this.namesById[key] || key, this.RORById[key] || '']
    },
    async fetchCategories() {
      if (this.categories) return this.categories
      if (this._categoriesPromise) return this._categoriesPromise

      this._categoriesPromise = api.get('/api/entity/categories')
        .then(resp => {
          this.categories = resp?.data?.category || []
          this._categoriesPromise = null
          return this.categories
        })
        .catch(err => {
          this._categoriesPromise = null
          throw err
        })

      return this._categoriesPromise
    },
    async getCategories() {
      return await this.fetchCategories()
    }
  },
})
