<template>
  <v-container fluid class="py-8">
    <v-card-title class="text-h4 text-center">
      <v-icon class="me-2">mdi-lock-alert-outline</v-icon>
      {{ hasToken ? 'Reset Password' : 'Forgot Password' }}
    </v-card-title>
    <v-card-subtitle class="text-center mb-4">
      {{ hasToken ? 'Enter your new password below' : 'Enter your email address to receive a password reset link' }}
    </v-card-subtitle>


    <v-form ref="form" class="form-lir">
      
      <!-- Step 1: Request password reset (no token) -->
      <div v-if="!hasToken">
        <v-row justify="center" >
          <v-col cols="10" sm="8">
            <v-text-field
              v-model="email"
              label="Email address"
              prepend-inner-icon="mdi-email"
              :rules="[rules.required(), rules.email()]"
              required
              hide-details="auto"
            ></v-text-field>
            <v-btn
              class="mt-4"
              color="primary"
              block
              @click="requestPasswordReset"
              :loading="loading"
            >
              Send Reset Link
            </v-btn>
            <v-btn
              class="mt-2"
              color="secondary"
              variant="outlined"
              block
              @click="goToLogin"
            >
              Back to Login
            </v-btn>
          </v-col>
        </v-row>
      </div>

      <!-- Step 2: Reset password with token -->
      <div v-else>
        <v-row justify="center" >
          <v-col cols="10" sm="8">
            <v-text-field
              v-model="newPassword"
              label="New Password"
              :type="showPassword ? 'text' : 'password'"
              prepend-inner-icon="mdi-lock"
              :rules="[rules.required(), rules.strongPassword()]"
              required
              hide-details="auto"
            >
              <template #append-inner>
                <v-icon
                  :icon="showPassword ? 'mdi-eye' : 'mdi-eye-off'"
                  @mousedown="showPassword = true"
                  @mouseup="showPassword = false"
                  @mouseleave="showPassword = false"
                  @touchstart="showPassword = true"
                  @touchend="showPassword = false"
                  style="cursor: pointer"
                />
              </template>
            </v-text-field>
          </v-col>
        </v-row>

        <v-row justify="center" >
          <v-col cols="10" sm="8">
            <v-text-field
              v-model="confirmPassword"
              label="Confirm New Password"
              :type="showConfirmPassword ? 'text' : 'password'"
              prepend-inner-icon="mdi-lock"
              :rules="[rules.required(), matchPassword()]"
              required
              hide-details="auto"
            >
              <template #append-inner>
                <v-icon
                  :icon="showConfirmPassword ? 'mdi-eye' : 'mdi-eye-off'"
                  @mousedown="showConfirmPassword = true"
                  @mouseup="showConfirmPassword = false"
                  @mouseleave="showConfirmPassword = false"
                  @touchstart="showConfirmPassword = true"
                  @touchend="showConfirmPassword = false"
                  style="cursor: pointer"
                />
              </template>
            </v-text-field>
          </v-col>
        </v-row>

        <v-row justify="center" >
          <v-col cols="10" sm="8">
            <v-alert variant="tonal" class="mt-4 mb-2">
              The password must be at least 8 characters long and must contain at least one number,
              one uppercase and one lowercase letter, and one special character from (@!%*?&$)
            </v-alert>
          </v-col>
        </v-row>

        <v-row justify="center" >
          <v-col cols="10" sm="8">
            <v-btn
              class="mt-4"
              color="primary"
              block
              @click="resetPassword"
              :loading="loading"
            >
              Reset Password
            </v-btn>
            <v-btn
              class="mt-2"
              color="secondary"
              variant="outlined"
              block
              @click="goToLogin"
            >
              Back to Login
            </v-btn>
          </v-col>
        </v-row>
      </div>
    </v-form>
  </v-container>
</template>

<script>
import api from '@/client/api'
import { useAuthStore } from '@/stores/authStore'
import { useSnackbarStore } from '@/stores/snackbar'
import { rules } from '@/utils/final'
import { useRouter, useRoute } from 'vue-router'

export default {
  name: 'PasswordReset',

  data() {
    return {
      rules,
      form: null,
      loading: false,
      email: '',
      token: '',
      newPassword: '',
      confirmPassword: '',
      showPassword: false,
      showConfirmPassword: false,
    }
  },

  created() {
    this.router = useRouter()
    this.route = useRoute()
    this.authStore = useAuthStore()
    this.snackbar = useSnackbarStore()
  },

  computed: {
    hasToken() {
      return !!this.token
    }
  },

  mounted() {
    this.token = this.route.query.token || ''
  },

  methods: {
    matchPassword() {
      return (val) => val === this.newPassword || 'Passwords do not match'
    },

    async requestPasswordReset() {
      const validationResult = await this.$refs.form?.validate()

      if (!validationResult?.valid) {
        this.snackbar.trigger({
          message: 'Please enter a valid email address',
          color: 'warning',
          icon: 'mdi-alert',
        })
        return
      }

      this.loading = true
      try {
        const response = await api.post('/api/reset-password', {
          email: this.email,
        })

        this.snackbar.trigger({
          message: response.data.message || 'Password reset link sent! Check your email.',
          color: 'success',
          icon: 'mdi-check',
        })

        setTimeout(() => {
          this.router.push('/login')
        }, 3000)
      } catch (error) {
        console.error('Error requesting password reset:', error)
        this.snackbar.trigger({
          message: error.response?.data?.error || 'Failed to send reset link. Please try again.',
          color: 'error',
          icon: 'mdi-close',
        })
      } finally {
        this.loading = false
      }
    },

    async resetPassword() {
      const validationResult = await this.$refs.form?.validate()

      if (!validationResult?.valid) {
        this.snackbar.trigger({
          message: 'Please fix the errors in the form',
          color: 'warning',
          icon: 'mdi-alert',
        })
        return
      }

      if (this.newPassword !== this.confirmPassword) {
        this.snackbar.trigger({
          message: 'Passwords do not match',
          color: 'error',
          icon: 'mdi-close',
        })
        return
      }

      this.loading = true
      try {
        const response = await api.patch('/api/reset-password', {
          token: this.token,
          password: this.newPassword,
          password_confirm: this.confirmPassword,
        })

        if (response.data.token) {
          this.authStore.setToken(response.data.token)
          if (response.data.user) {
            this.authStore.setUser(response.data.user)
          }
        }

        this.snackbar.trigger({
          message: response.data.message || 'Password reset successfully!',
          color: 'success',
          icon: 'mdi-check',
        })

        this.router.push('/')
      } catch (error) {
        console.error('Error resetting password:', error)
        this.snackbar.trigger({
          message: error.response?.data?.error || 'Failed to reset password. The link may have expired.',
          color: 'error',
          icon: 'mdi-close',
        })
      } finally {
        this.loading = false
      }
    },

    goToLogin() {
      this.router.push('/login')
    }
  }
}
</script>

<style scoped>
.form-lir {
  max-width: 600px;
  margin: 0 auto;
  padding: 2rem;
}

.logo {
  max-width: 200px;
  margin: 0 auto;
  display: block;
}

h1 {
  text-align: center;
  margin-top: 1.5rem;
  margin-bottom: 0.5rem;
}
</style>
