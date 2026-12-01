<template>
  <v-container fluid class="py-8">
    <v-card-title class="text-h4 text-center">
        <v-icon class="me-2">mdi-account-alert-outline</v-icon>
        Complete Your Registration
      </v-card-title>
      <v-card-subtitle class="text-center mb-4">
        {{ stepMessage }}
      </v-card-subtitle>

    <v-form class="form-lir" ref="form">
      <!-- Step 1: Email Verification (only if email not provided by OAuth) -->
      <div v-if="step === 1">
        <v-row justify="center">
          <v-col cols="10" sm="8">
            <v-text-field
              ref="mailfield"
              v-model="mail"
              label="Email address"
              prepend-inner-icon="mdi-email"
              :rules="[rules.required(), rules.email()]"
              required
              hide-details="auto"
            ></v-text-field>
          </v-col>
        </v-row>
        
        <v-row justify="center">
          <v-col cols="10" sm="8">
            <v-btn 
              color="primary" 
              block 
              @click="step1test"
              :loading="step1loading"
              class="mt-4"
            >
              Next
            </v-btn>
          </v-col>
        </v-row>
      </div>

      <!-- Step 2: Role Selection -->
      <div v-if="step === 2">
        <v-row justify="center">
          <v-col cols="10" sm="8">
            <v-form ref="formField">
              <!-- Show all name fields - disable those already provided by OAuth -->
              <v-row class="mb-2" v-if="isOrcidSignup">
                <v-col cols="12" sm="6">
                  <v-text-field
                    v-model="firstName"
                    label="First name"
                    prepend-inner-icon="mdi-account"
                    :rules="needsFirstName ? [rules.required(), rules.safeCharacters()] : [rules.safeCharacters()]"
                    :required="needsFirstName"
                    :readonly="!needsFirstName && firstName"
                    :disabled="!needsFirstName && firstName"
                    :hint="!needsFirstName && firstName ? 'Provided by Orcid' : ''"
                    persistent-hint
                    hide-details="auto"
                  ></v-text-field>
                </v-col>
                <v-col cols="12" sm="6">
                  <v-text-field
                    v-model="lastName"
                    label="Last name"
                    prepend-inner-icon="mdi-account"
                    :rules="needsLastName ? [rules.required(), rules.safeCharacters()] : [rules.safeCharacters()]"
                    :required="needsLastName"
                    :readonly="!needsLastName && lastName"
                    :disabled="!needsLastName && lastName"
                    :hint="!needsLastName && lastName ? 'Provided by Orcid' : ''"
                    persistent-hint
                    hide-details="auto"
                  ></v-text-field>
                </v-col>
              </v-row>
              <v-row class="mb-2" v-else>
                <v-col cols="12" sm="6">
                  <v-text-field
                    v-model="firstName"
                    label="First name"
                    prepend-inner-icon="mdi-account"
                    :rules="needsFirstName ? [rules.required(), rules.safeCharacters()] : [rules.safeCharacters()]"
                    :required="needsFirstName"
                    :readonly="!needsFirstName && firstName"
                    :disabled="!needsFirstName && firstName"
                    :hint="!needsFirstName && firstName ? 'Provided by federation' : ''"
                    persistent-hint
                    hide-details="auto"
                  ></v-text-field>
                </v-col>
                <v-col cols="12" sm="6">
                  <v-text-field
                    v-model="lastName"
                    label="Last name"
                    prepend-inner-icon="mdi-account"
                    :rules="needsLastName ? [rules.required(), rules.safeCharacters()] : [rules.safeCharacters()]"
                    :required="needsLastName"
                    :readonly="!needsLastName && lastName"
                    :disabled="!needsLastName && lastName"
                    :hint="!needsLastName && lastName ? 'Provided by federation' : ''"
                    persistent-hint
                    hide-details="auto"
                  ></v-text-field>
                </v-col>
              </v-row>
              <v-select
                label="Request a role"
                :items="roles"
                v-model="role"
                item-title="label"
                item-value="label"
                prepend-inner-icon="mdi-account-cog"
                :rules="[rules.required(), rules.safeCharacters()]"
                required
                hide-details="auto"
                class="mt-4"
              >
                <template v-slot:item="{ props, item }">
                  <v-list-item v-bind="props" :title="item.raw.label" :subtitle="item.raw.description">
                  </v-list-item>
                </template>
              </v-select>
              
              <!-- Role description -->
              <v-alert 
                v-if="role" 
                variant="tonal" 
                color="primary"
                class="mt-4"
                density="compact"
              >
                <strong>{{ role }}:</strong> {{ getRoleDescription(role) }}
              </v-alert>

              <v-select
                class="mt-4"
                label="Select your field of research"
                :items="fieldsOfResearch"
                v-model="fieldOfResearch"
                item-title="name"
                item-value="id"
                prepend-inner-icon="mdi-beaker"
                :rules="[rules.required()]"
                required
                hide-details="auto"
                multiple
              >
                <template #append>
                  <v-btn
                    variant="text"
                    size="small"
                    title="Request a new scientific domain"
                    @click.stop="requestScientificDomain"
                  >
                    <v-icon size="small">mdi-help-circle</v-icon>
                  </v-btn>
                </template>
              </v-select>

              <v-spacer class="my-4"></v-spacer>

              <v-text-field
                v-if="!isOrcidSignup"
                v-model="orcidNumber"
                label="ORCID Number (optional)"
                prepend-inner-icon="mdi-alpha-o-circle"
                placeholder="0000-0000-0000-0000"
                :rules="[rules.orcdi(), rules.safeCharacters()]"
                hide-details="auto"
              ></v-text-field>
            </v-form>
          </v-col>
        </v-row>
        
        <v-row justify="center">
          <v-col cols="10" sm="8">
            <v-btn 
              v-if="!emailProvidedByOAuth"
              color="secondary" 
              block 
              @click="step = 1" 
              variant="outlined"
              class="mt-4"
            >
              Back
            </v-btn>
            <v-btn 
              color="primary" 
              block 
              @click="validateAndSend"
              :class="emailProvidedByOAuth ? 'mt-4' : 'mt-2'"
            >
              Complete Registration
            </v-btn>
          </v-col>
        </v-row>
      </div>
    </v-form>

    <v-dialog v-model="showScientificDomainDialog" max-width="700">
      <v-card>
        <v-card-title class="d-flex justify-center">
          <v-icon class="mr-2">mdi-flask</v-icon>
          Request a new scientific domain
        </v-card-title>
        <v-divider></v-divider>
        <v-card-text>
          <p>Send a message to the admins to request a new scientific domain:</p>
          <v-text-field v-model="requestedScientificDomain" label="Scientific domain name"
            prepend-inner-icon="mdi-flask" :rules="[rules.required(), rules.safeCharacters()]"
            hide-details="auto"></v-text-field>
          <captcha-widget ref="captchaWidget"  class="mt-2" v-model="altchaPayload"></captcha-widget>
        </v-card-text>
        <v-divider></v-divider>
        <v-card-actions>
          <v-spacer></v-spacer>
          <v-btn variant="text" @click="closeScientificDomainDialog">Cancel</v-btn>
          <v-btn color="primary" @click="submitScientificDomainRequest">Send request</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>
  </v-container>
</template>

<script>
/**
 * OAuth Signup Completion
 * 
 * This component handles completing registration for users who signed up via:
 * - ORCID OAuth (receives tokenFastSignupOrcid)
 * - Federation/CAS OAuth (receives tokenFastSignupFede)
 * 
 * Flow:
 * 1. User arrives from OrcidCallback or backend CAS redirect with token in query
 * 2. Step 1: Verify/provide email address
 * 3. Step 2: Select role (admin, restricted admin, reviewer, researcher)
 * 4. Submit to /api/signup with the OAuth token and role
 */
import api from '@/client/api'
import { useSnackbarStore } from '@/stores/snackbar'
import { rules } from '@/utils/final'
import { useRoute, useRouter } from 'vue-router'
import CaptchaWidget from '@/components/CaptchaWidget.vue'

export default {
  name: 'SignUpOAuth',
  components: { CaptchaWidget },

  data() {
    return {
      rules,
      mail: '',
      firstName: '',
      lastName: '',
      role: null,
      fieldOfResearch: [],
      fieldsOfResearch: [],
      orcidNumber: '',
      tokenFastSignupOrcid: '',
      tokenFastSignupFede: '',
      step: 1,
      step1loading: false,
      emailProvidedByOAuth: false,
      missingFields: [],
      showScientificDomainDialog: false,
      requestedScientificDomain: '',
      altchaPayload: null,
      roles: [
        {
          label: 'user',
          value: 4,
          description: 'Can upload a dataset, also can edit their own dataset and manage their access.'
        },
        {
          label: 'reviewer',
          value: 3,
          description: 'Has the same rights as a user, plus can mark datasets as "reviewed", or leave a comment to deny the review.'
        },
      ],
    }
  },

  created() {
    this.router = useRouter()
    this.route = useRoute()
    this.snackbar = useSnackbarStore()
  },

  computed: {
    stepMessage() {
      if (this.step === 1) {
        return 'Please provide your email address to continue'
      } else {
        return 'Please complete your profile and select your role'
      }
    },
    needsFirstName() {
      return this.missingFields.includes('firstname')
    },
    needsLastName() {
      return this.missingFields.includes('lastname')
    },
    isOrcidSignup() {
      return this.tokenFastSignupOrcid && 
        (this.tokenFastSignupOrcid.includes('Orcid') || 
         this.tokenFastSignupOrcid.includes('orcid') ||
         this.route.query.tokenFastSignupOrcid)
    }
  },

  methods: {
    hasResearchFieldValue(field) {
      if (field === null || field === undefined) return false
      if (typeof field === 'number') return true
      if (typeof field === 'string') return field.trim().length > 0
      if (typeof field === 'object') {
        if (field.id !== null && field.id !== undefined && field.id !== '') return true
        return String(field.name || field.label || '').trim().length > 0
      }
      return false
    },

    resolveResearchFieldId(field) {
      if (!this.hasResearchFieldValue(field)) return null
      if (typeof field === 'number') return field
      if (typeof field === 'object') {
        if (field.id !== null && field.id !== undefined && field.id !== '') return field.id
        const normalized = String(field.name || field.label || '').trim().toLowerCase()
        const match = this.fieldsOfResearch.find(item => String(item?.name || '').trim().toLowerCase() === normalized)
        return match?.id ?? null
      }
      const normalized = String(field).trim().toLowerCase()
      const match = this.fieldsOfResearch.find(item => String(item?.name || '').trim().toLowerCase() === normalized)
      return match?.id ?? null
    },

    normalizeResearchFields(fields) {
      return (Array.isArray(fields) ? fields : [])
        .map(field => this.resolveResearchFieldId(field))
        .filter(field => field !== null && field !== undefined)
    },
    async requestScientificDomain() {
      this.showScientificDomainDialog = true
    },
    closeScientificDomainDialog() {
      this.showScientificDomainDialog = false
      this.requestedScientificDomain = ''
      this.altchaPayload = null
    },
    async submitScientificDomainRequest() {
      const domainName = String(this.requestedScientificDomain || '').trim()
      if (!domainName) {
        this.snackbar.trigger({
          message: 'Please enter a scientific domain name.',
          color: 'warning',
          icon: 'mdi-alert',
        })
        return
      }
      if (!this.altchaPayload) {
        this.snackbar.trigger({
          message: 'Please complete the captcha before sending your request.',
          color: 'warning',
          icon: 'mdi-alert',
        })
        return
      }
      try {
        await api.post('/api/message', {
          authorId: 'ADMIN',
          subject: 'Scientific domain addition request',
          message: `Requested domain: ${domainName}\nSource: SignUpOAuth`,
          userEmail: this.mail || undefined,
          userId: this.mail || undefined,
          altcha: this.altchaPayload,
        })
        this.closeScientificDomainDialog()
        this.altchaPayload = null
        this.$refs.captchaWidget?.reset?.()
        this.snackbar.trigger({
          message: 'Request sent. The domain will only be added after validation.',
          color: 'success',
          icon: 'mdi-check',
        })
      } catch (error) {
        console.error('Failed to send scientific domain request', error)
        this.snackbar.trigger({
          message: 'Failed to send request. Please try again later.',
          color: 'error',
          icon: 'mdi-close',
        })
      }
    },
    getRoleDescription(roleName) {
      const roleObj = this.roles.find((role) => role.label === roleName)
      return roleObj ? roleObj.description : ''
    },

    normalizeMissingFields(raw) {
      if (!raw) return []

      if (Array.isArray(raw)) {
        return raw
          .flatMap((entry) => String(entry).split(/[,;]+/))
          .map((field) => field.trim().toLowerCase())
          .filter(Boolean)
      }

      if (typeof raw === 'string') {
        let parsed = raw
        try {
          if (raw.trim().startsWith('[')) {
            parsed = JSON.parse(raw)
          }
        } catch {
          parsed = raw
        }

        if (Array.isArray(parsed)) {
          return parsed
            .map((field) => String(field).trim().toLowerCase())
            .filter(Boolean)
        }

        return String(parsed)
          .split(/[,;]+/)
          .map((field) => field.trim().toLowerCase())
          .filter(Boolean)
      }

      return []
    },

    normalizeMissingFlags(query) {
      if (!query) return []

      const fields = []
      const hasTruthy = (value) => value === 'true' || value === '1' || value === true || value === 1

      if (hasTruthy(query.missingFirstName) || hasTruthy(query.missingFirstname) || hasTruthy(query.firstnameMissing)) {
        fields.push('firstname')
      }
      if (hasTruthy(query.missingLastName) || hasTruthy(query.missingLastname) || hasTruthy(query.lastnameMissing)) {
        fields.push('lastname')
      }

      return fields
    },

    async sendSignUp() {
      try {
        const normalizedResearchFields = this.normalizeResearchFields(this.fieldOfResearch)
        const data = {
          orcidFastSignupToken: this.tokenFastSignupOrcid,
          fedeFastSignupToken: this.tokenFastSignupFede,
          email: this.mail ?? null,
          firstname: this.firstName || null,
          name: this.lastName || null,
          role: this.role,
          orcidSub: this.orcidNumber,
          research_field: normalizedResearchFields,
        }
        const res = await api.post('/api/signup', data)
        if (res.status === 201) {
          if (!this.emailProvidedByOAuth) {
            this.snackbar.trigger({
              message: 'Registration completed! Please check your email to verify your account.',
              color: 'success',
              icon: 'mdi-email-check',
            })
          } else {
            this.snackbar.trigger({
              message: 'Registration completed successfully!',
              color: 'success',
              icon: 'mdi-check',
            })
          }
        }
        this.router.push('/')
      } catch (e) {
        if (e.response?.status === 400) {
          const missing = this.normalizeMissingFields(e.response?.data?.missingFields)
          if (missing.length > 0) {
            this.missingFields = missing
          }
          this.snackbar.trigger({
            message: e.response.data.error,
            color: 'error',
            icon: 'mdi-close',
          })
        }
      }
    },

    async step1test() {
      const validationResult = await this.$refs.mailfield?.validate()
      const hasErrors = Array.isArray(validationResult) ? validationResult.length > 0 : validationResult?.valid === false

      if (hasErrors) return

      this.step1loading = true
      try {
        const res = await api.post('/api/check-email', {
          email: this.mail,
          orcidFastSignupToken: this.tokenFastSignupOrcid,
          fedeFastSignupToken: this.tokenFastSignupFede,
        })

        if (res.status === 200) {
          if (res.data.available) {
            this.step = 2
          } else {
            this.snackbar.trigger({
              message: res.data.message,
              color: 'primary',
              icon: 'mdi-information',
            })
            this.router.push('/')
          }
        }
      } catch (e) {
        if (e.response?.status === 400 || e.response?.status === 409) {
          this.snackbar.trigger({
            message: e.response.data.error,
            color: 'error',
            icon: 'mdi-close',
          })
        }

        this.router.push('/')
      } finally {
        this.step1loading = false
      }
    },

    async validateAndSend() {
      const validationResult = await this.$refs.formField?.validate()
      if (validationResult?.valid) {
        await this.sendSignUp()
      }
    },
  },

  async mounted() {
    const email = this.route.query.email
    const emailValue = this.route.query.emailValue
    const firstnameValue = this.route.query.firstname
    const lastnameValue = this.route.query.lastname
    const missingFieldsQuery = this.route.query.missingFields

    try {
      const response = await api.get('/api/category/all')
      if (response?.data?.categories) {
        this.fieldsOfResearch = response.data.categories
        this.fieldOfResearch = this.normalizeResearchFields(this.fieldOfResearch)
      } else {
        console.error('Failed to fetch scientific domains list')
      }
    } catch (e) {
      console.error('Failed to fetch scientific domains list', e)
    }
    
    if (this.route.query.tokenFastSignupOrcid) {
      this.tokenFastSignupOrcid = this.route.query.tokenFastSignupOrcid
    }
    if (this.route.query.tokenFastSignupFede) {
      this.tokenFastSignupFede = this.route.query.tokenFastSignupFede
    }
    
    if (emailValue) {
      this.mail = emailValue
    }
    if (firstnameValue) {
      this.firstName = firstnameValue
    }
    if (lastnameValue) {
      this.lastName = lastnameValue
    }
    
    const normalizedMissingFields = this.normalizeMissingFields(missingFieldsQuery)
    const normalizedMissingFlags = this.normalizeMissingFlags(this.route.query)
    this.missingFields = Array.from(new Set([...normalizedMissingFields, ...normalizedMissingFlags]))
    
    if (email === 'true' || email === 1) {
      this.step = 2
      this.emailProvidedByOAuth = true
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

.text-subtitle-1 {
  text-align: center;
}
</style>