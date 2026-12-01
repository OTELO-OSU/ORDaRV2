/**
 * Snackbar store - manages global notification/toast messages
 * Used to display success/error/info messages to users
 */

import { defineStore } from 'pinia'

export const useSnackbarStore = defineStore('snackbar', {
  state: () => ({
    show: false,       // Whether snackbar is currently visible
    message: '',       // Message text to display
    color: '',         // Color theme (success, error, info, warning)
    icon: '',          // Material Design Icon to display
    timeout: 4000,     // Auto-dismiss timeout in milliseconds
  }),
  actions: {
    /**
     * Display a snackbar notification
     * @param {Object} options - Snackbar configuration
     * @param {string} options.message - Message to display
     * @param {string} options.color - Color/theme (success, error, info, warning)
     * @param {string} options.icon - MDI icon name
     * @param {number} options.timeout - Auto-dismiss timeout (default: 4000ms)
     */
    trigger({ message, color, icon, timeout = 4000 }) {
      this.message = message
      this.color = color
      this.icon = icon
      this.timeout = timeout
      this.show = true
    },
  },
})