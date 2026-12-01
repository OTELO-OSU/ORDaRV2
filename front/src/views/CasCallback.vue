<template>
  <v-container class="d-flex justify-center align-center" style="min-height: 60vh;">
    <div class="text-center">
      <v-progress-circular
        indeterminate
        color="primary"
        size="64"
      ></v-progress-circular>
      <p class="mt-4 text-h6">Processing Federation authentication...</p>
    </div>
  </v-container>
</template>

<script setup>
/**
 * CAS/Federation OAuth Callback Handler
 * 
 * This component handles the callback from the backend after CAS authentication.
 * The backend authenticates with CAS and redirects here with status and user data.
 * 
 * Flow:
 * 1. User clicks "Login with your institution" -> Goes to /api/loginCAS
 * 2. Backend extracts CAS headers (mail, givenname, sn) and authenticates
 * 3. On success: Redirects to /callbackCas?status=success with token in cookie
 * 4. On error (user not found): Redirects to /callbackCas?status=error&email=...&token=...&firstname=...&lastname=...
 * 5. This component processes the redirect and:
 *    - If success: User is logged in, check for saved redirect and go there
 *    - If error: Redirect to signup completion with pre-filled data
 */
import { onMounted } from 'vue'
import { useRouter, useRoute } from 'vue-router'
import { useAuthStore } from '@/stores/authStore'
import { useSnackbarStore } from '@/stores/snackbar'
import api, { refreshApi } from '@/client/api'

const router = useRouter()
const route = useRoute()
const authStore = useAuthStore()
const snackbar = useSnackbarStore()

onMounted(async () => {
  const status = route.query.status
  const error = route.query.error
  
  // Handle CAS authorization errors
  if (error) {
    snackbar.trigger({
      message: String(error),
      color: 'error',
      icon: 'mdi-close',
    })
    router.push('/login')
    return
  }

  // Successful login - token is in cookie, user is authenticated
  if (status === 'success') {
    snackbar.trigger({
      message: 'Successfully logged in with your institution!',
      color: 'success',
      icon: 'mdi-check',
    })

    // Verify the user is actually logged in by trying to access protected resource
    try {
      // Exchange the auth cookie for an access token and user via refresh endpoint
      const res = await refreshApi.post('/api/refresh')
      const newToken = res.data?.token
      const user = res.data?.user

      if (newToken) {
        authStore.setToken(newToken)
      }
      if (user) {
        authStore.setUser(user)
      }

      // Check for redirect after login
      const redirectPath = sessionStorage.getItem('redirectAfterLogin')
      sessionStorage.removeItem('redirectAfterLogin')

      const destination = (typeof redirectPath === 'string' && /^\/(?!\/)/.test(redirectPath)) ? redirectPath : '/'
      if (destination) {
        router.push(destination)
      } else {
        router.push('/')
      }
      return
    } catch (err) {
      console.error('User verification / token exchange failed after CAS login:', err)
      // Fall through to error handling below
    }
  }

  // User not found - need to complete signup
  if (status === 'error') {
    const fastSignupToken = route.query.token
    const userEmail = route.query.email
    const userFirstname = route.query.firstname
    const userLastname = route.query.lastname
    const missingFields = route.query.missingFields

    if (!fastSignupToken) {
      snackbar.trigger({
        message: 'Invalid Federation callback: missing signup token',
        color: 'error',
        icon: 'mdi-close',
      })
      router.push('/login')
      return
    }

    snackbar.trigger({
      message: 'Please complete your registration',
      color: 'primary',
      icon: 'mdi-information',
    })

    const rawEmail = userEmail
    const hasEmail = rawEmail !== false && rawEmail !== null && rawEmail !== undefined && rawEmail !== ''

    const query = { tokenFastSignupFede: fastSignupToken }
    if (hasEmail) {
      query.email = 'true'
      if (userEmail) {
        query.emailValue = userEmail
      }
    }
    if (userFirstname) {
      query.firstname = userFirstname
    }
    if (userLastname) {
      query.lastname = userLastname
    }
    if (missingFields) {
      query.missingFields = missingFields
    }

    router.push({ name: 'SignUpOAuth', query })
    return
  }

  // No valid status found
  snackbar.trigger({
    message: 'Invalid Federation callback parameters',
    color: 'error',
    icon: 'mdi-close',
  })
  router.push('/login')
})
</script>

