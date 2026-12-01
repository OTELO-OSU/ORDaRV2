<template>    
    <v-container fluid class="py-8">
      <v-card-title class="text-h4 text-center">
        <v-icon class="me-2">mdi-email-check-outline</v-icon>
        <b>Email Verification</b>
      </v-card-title>
      <v-card-subtitle class="text-center mb-4">
        Verify your email address to activate your account.
      </v-card-subtitle>

      <!-- Loading State -->
      <div v-if="loading" class="text-center">
        <v-progress-circular indeterminate color="primary" size="50"></v-progress-circular>
        <p class="mt-4">Verifying your email...</p>
      </div>

      <!-- Success State -->
      <div v-else-if="success" class="text-center">
        <v-icon size="64" color="success" class="mb-4">mdi-check-circle</v-icon>
        <v-card-title>Email successfully verified!</v-card-title>
        <v-card-subtitle class="mb-6">Your email has been confirmed. You can now log in to your account.</v-card-subtitle>
        <div class="d-flex justify-center">
          <v-btn color="primary" to="/login">Go to Login</v-btn>
        </div>
      </div>

      <!-- Error State -->
      <div v-else-if="error" class="text-center">
        <v-card-title>
          <v-icon size="64" color="error" class="mb-4">mdi-alert-circle</v-icon>
          Verification Failed
        </v-card-title>
        <v-card-subtitle class="mb-6">{{ error }}</v-card-subtitle>
      </div>
    </v-container>
</template>

<script >
import { useRoute } from 'vue-router'
import api from '@/client/api'

export default {
  name: "EmailValidation",

  data() {
    return {
      loading: true,
      success: false,
      error: ''
    }
  },

  created() {
    this.route = useRoute()
  },

  async mounted() {
    const token = this.route.query.token

    if (!token) {
      this.error = 'No verification token provided.'
      this.loading = false
      return
    }

    try {
      const response = await api.get(`/api/mail/validate/${token}`)
      
      // Axios automatically parses JSON and throws on non-2xx status
      this.success = true
    } catch (err) {
      // Handle axios error response
      const errorMessage = err.response?.data?.error || 
                          err.response?.data?.message || 
                          'Failed to verify email. The link may have expired.'
      this.error = errorMessage
      console.error('Validation error:', err)
    } finally {
      this.loading = false
    }
  },
}

</script>
