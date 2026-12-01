<template>
  <v-container class="d-flex justify-center align-center" style="min-height: 60vh;">
    <div class="text-center">
      <v-progress-circular
        indeterminate
        color="primary"
        size="64"
      ></v-progress-circular>
      <p class="mt-4 text-h6">Processing ORCID authentication...</p>
    </div>
  </v-container>
</template>

<script>
/**
 * ORCID OAuth Callback Handler
 * 
 * This component handles the OAuth redirect from ORCID after user authorization.
 * 
 * Flow:
 * 1. User clicks "Login with ORCID" -> Redirects to ORCID_AUTH_LINK
 * 2. ORCID authenticates user and redirects back to /orcid?code=xxx
 * 3. This component calls POST /api/orcid/login/{code}
 * 4. Backend validates code and returns one of:
 *    a) Success: {token, user} - User logged in
 *    b) User not found: {error, data: {token, email?}} - Redirect to signup
 *    c) Validation pending: Account exists but not validated
 *    d) Error: ORCID already linked, invalid code, etc.
 * 
 * Note: Federation/CAS login uses a different flow through /api/loginCAS
 * which is handled entirely by the backend and redirects accordingly.
 */
import { useRouter, useRoute } from 'vue-router'
import { useAuthStore } from '@/stores/authStore'
import { useSnackbarStore } from '@/stores/snackbar'
import api from '@/client/api'

export default {
  name: 'OrcidCallback',

  created() {
    this.router = useRouter()
    this.route = useRoute()
    this.authStore = useAuthStore()
    this.snackbar = useSnackbarStore()
  },

  mounted() {
    this.processOrcidCallback()
  },

  methods: {
    redirectToPostOrcidTarget(returnToSignup, returnToProfile) {
      sessionStorage.removeItem('orcidMode')
      sessionStorage.removeItem('returnToSignup')
      sessionStorage.removeItem('returnToProfile')
      this.router.push(returnToSignup ? '/signup' : returnToProfile ? '/profile' : '/')
    },

    async processOrcidNumberFlow(code, returnToSignup, returnToProfile) {
      try {
        await api.post(`/api/orcid/login/${code}`)
        this.snackbar.trigger({
          message: 'ORCID number retrieved successfully',
          color: 'success',
          icon: 'mdi-check',
        })
      } catch (err) {
        const data = err.response?.data
        const orcidSub =
          data?.data?.orcidSub ||
          data?.data?.orcid_sub ||
          data?.data?.sub ||
          data?.orcidSub ||
          data?.orcid_sub ||
          data?.sub ||
          null

        if (orcidSub) {
          sessionStorage.setItem('orcidNumberFromAuth', orcidSub)
          sessionStorage.removeItem('orcidMode')

          if (returnToSignup) {
            sessionStorage.removeItem('returnToSignup')
            this.router.push('/inscription')
          } else if (returnToProfile) {
            sessionStorage.removeItem('returnToProfile')
            this.router.push('/profile')
          } else {
            this.router.push('/')
          }
          return
        }

        this.snackbar.trigger({
          message: 'Could not retrieve ORCID number',
          color: 'error',
          icon: 'mdi-close',
        })
        this.redirectToPostOrcidTarget(returnToSignup, returnToProfile)
        return
      }

      this.redirectToPostOrcidTarget(returnToSignup, returnToProfile)
    },

    handleFastSignup(data) {
      const fastSignupToken =
        data?.data?.token ||
        data?.tokenFastSignupOrcid ||
        data?.tokenFastSignupFede ||
        data?.token
      const rawEmail = data?.data?.email || data?.email
      const fastSignupEmail = typeof rawEmail === 'string' && rawEmail ? rawEmail : null
      const hasEmail = rawEmail !== false && rawEmail !== null && rawEmail !== undefined && rawEmail !== ''
      const fastSignupFirstname = data?.data?.firstname || data?.firstname || null
      const fastSignupLastname = data?.data?.lastname || data?.name || data?.lastname || null
      const fastSignupMissingFields = data?.data?.missingFields || data?.missingFields || null

      if (!fastSignupToken) return false

      this.snackbar.trigger({
        message: data?.error || data?.message || 'Please complete your registration',
        color: 'primary',
        icon: 'mdi-information',
      })

      const query = { tokenFastSignupOrcid: fastSignupToken }
      if (hasEmail) {
        query.email = 'true'
        if (fastSignupEmail) query.emailValue = fastSignupEmail
      }
      if (fastSignupFirstname) query.firstname = fastSignupFirstname
      if (fastSignupLastname) query.lastname = fastSignupLastname
      if (fastSignupMissingFields) {
        query.missingFields = Array.isArray(fastSignupMissingFields)
          ? fastSignupMissingFields.join(',')
          : String(fastSignupMissingFields)
      }

      this.router.push({ name: 'SignUpOAuth', query })
      return true
    },

    async processOrcidCallback() {
      const code = this.route.query.code
      const error = this.route.query.error

      if (error) {
        this.snackbar.trigger({
          message: `ORCID authorization failed: ${error}`,
          color: 'error',
          icon: 'mdi-close',
        })
        this.router.push('/login')
        return
      }

      if (!code) {
        this.snackbar.trigger({
          message: 'No authorization code received from ORCID',
          color: 'error',
          icon: 'mdi-close',
        })
        this.router.push('/login')
        return
      }

      const linkMode = sessionStorage.getItem('orcidLinkMode')
      const orcidMode = sessionStorage.getItem('orcidMode')
      const returnToSignup = sessionStorage.getItem('returnToSignup')
      const returnToProfile = sessionStorage.getItem('returnToProfile')

      if (linkMode === 'link' && this.authStore.accessToken) {
        this.router.push({ name: 'UserProfile', query: { code } })
        return
      }

      if (orcidMode === 'getNumber') {
        await this.processOrcidNumberFlow(code, returnToSignup, returnToProfile)
        return
      }

      try {
        const response = await api.post(`/api/orcid/login/${code}`)

        if (response.data.token && response.data.user) {
          this.authStore.setToken(response.data.token)
          this.authStore.setUser(response.data.user)

          this.snackbar.trigger({
            message: 'Successfully logged in with ORCID!',
            color: 'success',
            icon: 'mdi-check',
          })

          const redirectPath = sessionStorage.getItem('redirectAfterLogin')
          sessionStorage.removeItem('redirectAfterLogin')
          const destination = (typeof redirectPath === 'string' && /^\/(?!\/)/.test(redirectPath)) ? redirectPath : '/'
          this.router.push(destination)
        }
      } catch (err) {
        const status = err.response?.status
        const data = err.response?.data

        if (this.handleFastSignup(data)) {
          return
        }

        if (status === 500 && data?.error && data?.data) {
          const signupToken = data.data.token
          const email = data.data.email || null
          const missingFields = data.data.missingFields || data.missingFields || null
          const firstname = data.data.firstname || data.firstname || null
          const lastname = data.data.lastname || data.name || data.lastname || null

          this.snackbar.trigger({
            message: data.error || 'Please complete your registration',
            color: 'primary',
            icon: 'mdi-information',
          })

          const query = { tokenFastSignupOrcid: signupToken }
          if (email) {
            query.email = 'true'
            query.emailValue = email
          }
          if (firstname) query.firstname = firstname
          if (lastname) query.lastname = lastname

          const orcidNumberFromData = data.data.orcidNumber || data.data.orcid || data.orcidNumber || data.orcid || null
          if (orcidNumberFromData) {
            query.orcidNumber = orcidNumberFromData
          }
          if (missingFields) {
            query.missingFields = Array.isArray(missingFields)
              ? missingFields.join(',')
              : String(missingFields)
          }
          this.router.push({ name: 'SignUpOAuth', query })
        } else if (status === 403 || status === 401) {
          const message = data?.info || data?.warning || Object.values(data || {})[0] || 'Your account is pending validation'

          this.snackbar.trigger({
            message: typeof message === 'string' ? message : 'Account validation required',
            color: 'warning',
            icon: 'mdi-alert',
          })
          this.router.push('/login')
        } else if (data?.blocking === false) {
          this.router.push('/login')
        } else if (data?.blocking === true) {
          this.snackbar.trigger({
            message: data.message || 'This ORCID is already linked to another account',
            color: 'error',
            icon: 'mdi-close',
          })
          this.router.push('/login')
        } else if (status === 400) {
          this.snackbar.trigger({
            message: data?.error || 'Invalid or expired ORCID authorization code',
            color: 'error',
            icon: 'mdi-close',
          })
          this.router.push('/login')
        } else {
          this.snackbar.trigger({
            message: data?.error || data?.message || 'ORCID login failed. Please try again.',
            color: 'error',
            icon: 'mdi-close',
          })
          console.error('ORCID login error:', err.response?.data)
          this.router.push('/login')
        }
      }
    }
  }
}
</script>
