/**
 * API client configuration using Axios
 * Handles HTTP requests with automatic JWT token management and refresh
 */

import axios from 'axios'
import { API_HOST } from '@/utils/final'
import { useAuthStore } from '@/stores/authStore'

/**
 * Main API client instance with JWT token authentication
 * Automatically includes auth token in requests and handles token refresh on 401 errors
 */
const api = axios.create({
  baseURL: API_HOST,
  withCredentials: true, // Include cookies in cross-origin requests
  // Custom request transformer to handle FormData and JSON
  transformRequest: [
    (data, headers) => {
      // Don't modify FormData, let browser set Content-Type with boundary
      if (data instanceof FormData) {
        if (headers && headers['Content-Type']) {
          delete headers['Content-Type']
        }
        return data
      }

      // Only set JSON Content-Type when there is a request body
      if (data !== undefined && data !== null) {
        if (headers) headers['Content-Type'] = 'application/json'
      } else if (headers && headers['Content-Type']) {
        // Remove Content-Type for requests without a body (e.g., GET)
        delete headers['Content-Type']
      }

      // Convert objects to JSON strings
      if (typeof data === 'string') return data
      return data === undefined || data === null ? data : JSON.stringify(data)
    },
  ],
  // Parse JSON responses safely
  transformResponse: [
    (data) => {
      try {
        return JSON.parse(data)
      } catch {
        return data
      }
    },
  ],
})

/**
 * Separate API client for token refresh endpoint
 * Uses cookies for authentication instead of JWT Bearer token
 */
export const refreshApi = axios.create({
  baseURL: API_HOST,
  withCredentials: true,
})

/**
 * Request interceptor - adds JWT token to all requests
 */
api.interceptors.request.use(
  (config) => {
    const authStore = useAuthStore()

    // Add Authorization header if token exists and header is not already set
    if (authStore.accessToken && !config.headers.Authorization) {
      config.headers.Authorization = `Bearer ${authStore.accessToken}`
    }

    return config
  },
  (error) => Promise.reject(error),
)

/**
 * Response interceptor - handles token refresh on authentication errors
 */
api.interceptors.response.use(
  (response) => response,
  async (error) => {
    console.error('[API ERROR]', error)

    const originalRequest = error.config

    // Handle Blob error responses (e.g., from file downloads)
    if (
      error.response &&
      error.response.data instanceof Blob &&
      error.response.data.type === 'application/json'
    ) {
      const text = await error.response.data.text()
      const json = JSON.parse(text)
      error.response.data = json
    }

    // Attempt token refresh on 401 errors (expired or missing token)
    if (
      (error.response?.status === 401 && error.response?.data?.message === 'Expired JWT Token') ||
      (error.response?.data?.message === 'JWT Token not found' && !originalRequest._retry)
    ) {
      originalRequest._retry = true

      try {
        // Request new token using refresh token cookie
        const res = await refreshApi.post('/api/refresh')
        const newToken = res.data.token
        const user = res.data.user

        // Update store with new token and user data
        const authStore = useAuthStore()
        authStore.setUser(user)
        authStore.setToken(newToken)

        // Retry original request with new token
        originalRequest.headers.Authorization = `Bearer ${newToken}`

        return api(originalRequest)
      } catch (refreshError) {
        // Refresh failed - clear auth data and force re-login
        console.error('Refresh failed:', refreshError)
        const authStore = useAuthStore()
        authStore.clear()
        return Promise.reject(refreshError)
      }
    }

    return Promise.reject(error)
  },
)

export default api