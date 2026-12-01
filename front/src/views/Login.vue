<template>
  <v-container fluid class="py-8">
   <v-card-title class="text-h4 text-center">
        <v-icon class="me-2">mdi-login</v-icon>
        <b>Login</b>
      </v-card-title>
    <v-card-subtitle class="text-center mb-4">
      Login to your account to access your personalized dashboard. 
    </v-card-subtitle>

    <v-form ref="form" class="form-lir">
      <br />
      <v-row justify="center">
        <v-col cols="10" sm="8">
          <v-text-field
            v-model="username"
            label="Email address"
            prepend-inner-icon="mdi-account"
            required
            :rules="[rules.email(), rules.required()]"
            hide-details="auto"
          ></v-text-field>
        </v-col>
      </v-row>
      <v-row justify="center">
        <v-col cols="10" sm="8">
          <v-text-field
            v-model="password"
            label="Password"
            :type="showPassword ? 'text' : 'password'"
            prepend-inner-icon="mdi-lock"
            :rules="[rules.required()]"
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
          </v-text-field> </v-col
      ></v-row>

      <v-row id="login-form_button" justify="center">
        <v-col cols="10" sm="8">
          <v-btn class="mt-4" color="primary" block @click="login">Login</v-btn>

          <v-divider class="my-4"></v-divider>
          <div class="text-center mb-2">Or login with</div>

          <div v-if="!mdAndDown">
            <v-btn
              class="mt-4 fede-btn"
              :href="API_HOST + '/loginCAS'"
              prepend-icon="mdi-bank"
              color="#e93b3c"
              block
            >Your institution</v-btn>
            <v-btn class="mt-4" color="#a6ce39" block @click="loginWithOrcid">
              <template #prepend>
                <v-icon>mdi-alpha-o-circle</v-icon>
              </template>
              <template #default>ORCID</template>
            </v-btn>

            <v-divider class="my-4"></v-divider>

            <v-alert variant="tonal" class="mt-4 text-center"
              >Not registered yet?
              <RouterLink to="inscription">Create an account</RouterLink></v-alert
            >
            <v-alert variant="tonal" class="mt-4 text-center"
              >Forgot your password?
              <RouterLink :to="{ name: 'PasswordReset' }">Reset it</RouterLink></v-alert
            >
            <v-alert variant="tonal" class="mt-4 text-center"
              >Did not receive validation email?
              <a href="#" @click.prevent="sendmailDialog = true">Resend validation email</a></v-alert
            >
          </div>
          <div v-else class="d-flex justify-center flex-column">
            <div class="mt-5 d-flex justify-center align-center">
              <v-btn color="#e93b3c" icon="mdi-bank" variant="flat" class="fede-btn" :href="API_HOST + '/loginCAS'"></v-btn>
              <v-btn color="#a6ce39" icon ="mdi-alpha-o-circle" class="ml-5" @click="loginWithOrcid"></v-btn>
            </div>

            <v-divider class="my-4"></v-divider>

            <RouterLink class="text-center mt-1" to="inscription">Sign up</RouterLink>
            <RouterLink class="text-center mt-1" :to="{ name: 'PasswordReset' }"
              >Forgot password</RouterLink
            >
            <RouterLink class="text-center mt-1" to="#" @click.prevent="sendmailDialog = true"
              >Resend validation email</RouterLink
            >
          </div>
        </v-col>
      </v-row>
    </v-form>

    <v-dialog v-model="sendmailDialog" max-width="700">
      <v-card>
        <v-card-title class="d-flex justify-center">
          <v-icon class="mr-2">mdi-email</v-icon>
          Send Validation Email
        </v-card-title>
        <v-divider></v-divider>
        <v-card-text>
          <v-text-field
            v-model="username"
            label="Enter your email address"
            prepend-inner-icon="mdi-email"
            :rules="[rules.email(), rules.required()]"
            hide-details="auto"
          ></v-text-field>
        </v-card-text>
        <v-divider></v-divider>
        <v-card-actions>
          <v-spacer></v-spacer>
          <v-btn variant="text" @click="sendmailDialog = false">Cancel</v-btn>
          <v-btn color="primary" @click="sendmail">Send Email</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

  </v-container>
</template>

<script setup>
import api from '@/client/api'
import { useAuthStore } from '@/stores/authStore'
import { useSnackbarStore } from '@/stores/snackbar'
import { ref } from 'vue'
import { useRouter } from 'vue-router'
import { useDisplay } from 'vuetify/lib/composables/display'
import { API_HOST, ORCID_AUTH_LINK, rules } from '@/utils/final'

const username = ref('')
const password = ref('')
const router = useRouter()
const snackbar = useSnackbarStore()
const showPassword = ref(false)
const form = ref()

let sendmailDialog = ref(false)

const { mdAndDown } = useDisplay()

function tb64(username, password) {
  const chain = username + ':' + password
  return 'Basic ' + btoa(chain)
}

function loginWithOrcid() {
  window.location.href = ORCID_AUTH_LINK
}

async function sendmail() {
  const response = await api.post('/api/sendValidationMail', { email: username.value })
  sendmailDialog.value = false
  if (response.status === 200) {
    snackbar.trigger({
      message: 'Validation email sent! Please check your inbox.',
      color: 'success',
      icon: 'mdi-check',
    })
  }
  else {
    snackbar.trigger({
      message: response.data?.message || response.data?.error || 'Failed to send validation email. Please try again.',
      color: 'error',
      icon: 'mdi-close',
    })
    console.error('Send validation email error details:', response.data)
  }
}

async function login() {
  try {
    const { valid } = await form.value.validate()
    if (valid) {

      const key = 'ordar_anonymous_token'
      let token = localStorage.getItem(key)
      if (!token) {
        token = (typeof crypto !== 'undefined' && crypto.randomUUID)
          ? crypto.randomUUID()
          : 'anon-' + Math.random().toString(36).slice(2) + Date.now().toString(36)
        localStorage.setItem(key, token)
      }

      const response = await api.post(
        '/api/login',
        {token: token},
        {
          headers: {
            Authorization: tb64(username.value, password.value),
          },
        },
      )
      snackbar.trigger({
        message: 'Login successful!',
        color: 'success',
        icon: 'mdi-check',
      })
      const authStore = useAuthStore()
      authStore.setToken(response.data.token)
      authStore.setUser(response.data.user)
      
      // Check if there's a redirect destination saved
      const redirectPath = sessionStorage.getItem('redirectAfterLogin')
      sessionStorage.removeItem('redirectAfterLogin')
      
      const destination = (typeof redirectPath === 'string' && /^\/(?!\/)/.test(redirectPath)) ? redirectPath : '/'
      if (destination) {
        router.push(destination)
      } else {
        router.push('/')
      }
    }
  } catch (err) {
    if (err.response && err.response.status === 401) {
      snackbar.trigger({
        message: err.response.data.error || err.response.data.message || 'Invalid email or password',
        color: 'error',
        icon: 'mdi-close',
      })
    } else if (err.response && err.response.status === 403) {
      // Extract the validation message from the response
      const data = err.response.data
      // The backend sends errors with a prefix key like 'info' or 'warning'
      const message = data.info || data.warning || Object.values(data)[0] || 'Account validation required'
      
      snackbar.trigger({
        message: typeof message === 'string' ? message : 'Your account is pending validation',
        color: 'warning',
        icon: 'mdi-alert',
      })
    } else {
      snackbar.trigger({
        message: err.response?.data?.message || err.response?.data?.error || 'Login failed. Please try again.',
        color: 'error',
        icon: 'mdi-close',
      })
      console.error('Login error details:', err.response?.data)
    }
  }
}
</script>
