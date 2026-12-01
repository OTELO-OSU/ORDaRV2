/**
 * Authentication store - manages user authentication state and JWT tokens
 *
 * The access token is kept in memory ONLY (never persisted to localStorage/sessionStorage):
 * any XSS or malicious extension able to read localStorage would otherwise be able to
 * steal and reuse the bearer token until it expires. Session continuity across page
 * reloads instead relies on the HttpOnly, Secure, SameSite refresh_token cookie
 * (see restoreSession(), called once at app startup) — the cookie itself is never
 * reachable from JavaScript.
 */

import { defineStore } from 'pinia'
import axios from 'axios'
import { API_HOST } from '@/utils/final'

export const useAuthStore = defineStore('auth', {
  state: () => ({
    // JWT access token for API authentication — in-memory only, see module docblock above
    accessToken: null,
    // User information
    user: {
      email: '',                    // User email address
      roles: [],                    // User roles (ROLE_USER, ROLE_ADMIN, ROLE_VERIFIED, etc.)
      mailValidation: false,        // Whether email has been validated
      masterValidation: false,      // Whether account has been validated by admin
      name: '',                     // User last name
      firstname: '',                // User first name
      areOrcidLinked: '',           // Whether ORCID account is linked
      orcid_sub:'',                 // ORCID subject identifier
      subscription: '',             // User subscription list (only authors)
    },
  }),
  actions: {
    /**
     * Set the JWT access token
     * @param {string} token - JWT access token
     */
    setToken(token) {
      this.accessToken = token
    },
    /**
     * Update user information
     * @param {Object} user - User data object
     */
    setUser(user) {
      this.user = user
    },
    /**
     * Attempt to silently restore a session on app startup using the HttpOnly
     * refresh_token cookie (never touches localStorage). No-ops (stays logged out)
     * if there is no valid refresh cookie.
     */
    async restoreSession() {
      try {
        const response = await axios.post(`${API_HOST}/api/refresh`, null, { withCredentials: true })
        this.setToken(response.data.token)
        this.setUser(response.data.user)
      } catch (e) {
        this.clear()
      }
    },
    /**
     * Refresh logged user information from API
     * Useful after profile/subscription updates to keep store in sync.
     */
    async refreshUserFromApi() {
      const headers = this.accessToken ? { Authorization: `Bearer ${this.accessToken}` } : undefined
      const response = await axios.get(`${API_HOST}/api/userInfo`, {
        withCredentials: true,
        headers,
      })
      const refreshedUser = response.data?.user || response.data
      this.setUser(refreshedUser)
      return refreshedUser
    },
    /**
     * Clear all authentication data (logout)
     */
    clear() {
      this.accessToken = null
      this.user = {
        email: '',
        roles: [],
        mailValidation: false,
        masterValidation: false,
        name: '',
        firstname: '',
        areOrcidLinked: '',
        orcid_sub:'',
        subscription: '',
      }
    },
  },
})

