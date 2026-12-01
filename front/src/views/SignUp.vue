<template>
  <v-container fluid class="py-8">
    <v-card-title class="text-h4 text-center">
        <v-icon class="me-2">mdi-account-details-outline</v-icon>
        <b>Sign Up</b>
      </v-card-title>
    <v-card-subtitle class="text-center mb-4">
      Create an account to start using ORDaR and access personalized features.
    </v-card-subtitle>

    <v-form class="form-lir" ref="formsignup">
      <br />
      <v-row justify="center">
        <v-col cols="10" sm="8">
          <v-text-field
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
        <v-col cols="10" sm="4">
          <v-text-field
            v-model="nom"
            label="Last name"
            prepend-inner-icon="mdi-account"
            :rules="[rules.required(), rules.safeCharacters()]"
            required
            hide-details="auto"
          ></v-text-field>
        </v-col>
        <v-col cols="10" sm="4">
          <v-text-field
            v-model="prenom"
            prepend-inner-icon="mdi-account"
            label="First name"
            :rules="[rules.required(), rules.safeCharacters()]"
            required
            hide-details="auto"
          ></v-text-field>
        </v-col>
      </v-row>

      <v-row justify="center">
        <v-col cols="10" sm="8">
          <v-select
            label="Request a role"
            :items="roles"
            v-model="role"
            item-title="label"
            item-value="label"
            prepend-inner-icon="mdi-account-cog"
            :rules="[rules.required()]"
            ref="roleField"
            @update:model-value="
              () => {
                city = null
              }
            "
            hide-details="auto"
          >
            <template v-slot:item="{ props, item }">
              <v-list-item v-bind="props" :title="item.raw.label" :subtitle="item.raw.description">
              </v-list-item>
            </template>
          </v-select>
        </v-col>
      </v-row>

      <v-row justify="center">
        <v-col cols="10" sm="8">
          <v-text-field
            v-model="orcidNumber"
            label="ORCID Number (optional)"
            prepend-inner-icon="mdi-alpha-o-circle"
            placeholder="0000-0000-0000-0000"
            :rules="orcidNumber ? [rules.orcdi(), rules.safeCharacters()] : [rules.safeCharacters()]"
            hide-details="auto"
          >
            <template #append>
              <v-btn
                size="small"
                color="primary"
                @click="getOrcidNumber"
                :disabled="!!orcidNumber"
              >
                Get from ORCID
              </v-btn>
            </template>
          </v-text-field>
        </v-col>
      </v-row>

      <v-row justify="center">
        <v-col cols="10" sm="8">
          <div class="d-flex align-center ga-2">
            <v-select
              class="flex-grow-1"
              label="Select your field of research"
              :items="fieldsOfResearch"
              v-model="fieldOfResearch"
              item-title="name"
              item-value="id"
              prepend-inner-icon="mdi-beaker"
              :rules="[rules.required()]"
              required
              multiple
              hide-details="auto"
            ></v-select>
            <v-btn
              variant="text"
              size="small"
              title="Request a new scientific domain"
              @click="requestScientificDomain"
            >
              <v-icon size="small">mdi-help-circle</v-icon>
            </v-btn>
          </div>
        </v-col>
      </v-row>

      <v-row justify="center">
        <v-col cols="10" sm="8">
        </v-col>
      </v-row>

      <v-row justify="center">
        <v-col cols="10" sm="8">
          <v-text-field
            v-model="pass"
            :type="showPassword ? 'text' : 'password'"
            label="Password"
            prepend-inner-icon="mdi-lock"
            required
            :rules="[rules.required(), rules.strongPassword()]"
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
              /> </template
          ></v-text-field>
        </v-col>
      </v-row>

      <v-row justify="center">
        <v-col cols="10" sm="8">
          <v-alert variant="tonal" class="mb-3">
            The password must be at least 8 characters long and must contain at least one number,
            one uppercase and one lowercase letter, and one special character from (@!%*?&$)
          </v-alert>
        </v-col>
      </v-row>

      <v-row justify="center">
        <v-col cols="10" sm="8">
          <v-text-field
            v-model="passVerif"
            :type="showVerifPassword ? 'text' : 'password'"
            label="Confirm password"
            prepend-inner-icon="mdi-lock"
            required
            :rules="[rules.required(), matchPassword()]"
            hide-details="auto"
          >
            <template #append-inner>
              <v-icon
                :icon="showVerifPassword ? 'mdi-eye' : 'mdi-eye-off'"
                @mousedown="showVerifPassword = true"
                @mouseup="showVerifPassword = false"
                @mouseleave="showVerifPassword = false"
                @touchstart="showVerifPassword = true"
                @touchend="showVerifPassword = false"
                style="cursor: pointer"
              />
            </template>
          </v-text-field>
        </v-col>
      </v-row>
      <v-row justify="center">
        <v-col cols="10" sm="8" id="signup-form_button">
          <v-btn class="mt-4" color="primary" block @click="validateAndSend">Sign Up</v-btn>
          
          <v-divider class="my-4"></v-divider>
          
          <div class="text-center mb-2">Or sign up with</div>
          
          <div v-if="!mdAndDown">
            <v-btn
              class="mt-2 fede-btn"
              :href="API_HOST + '/loginCAS'"
              prepend-icon="mdi-bank"
              color="#e93b3c"
              block
            >
              your institution
            </v-btn>
            
            <v-btn class="mt-2" color="#a6ce39" block @click="signupWithOrcid">
              <template #prepend>
                <v-icon>mdi-alpha-o-circle</v-icon>
              </template>
              <template #default> ORCID</template>
            </v-btn>
          </div>
          <div v-else class="d-flex justify-center flex-column">
            <div class="mt-5 d-flex justify-center align-center">
              <v-btn class="fede-btn" color="#e93b3c" icon="mdi-bank" :href="API_HOST + '/loginCAS'"></v-btn>
              <v-btn class="ml-5" color="#a6ce39" icon="mdi-alpha-o-circle" @click="signupWithOrcid"></v-btn>
            </div>
          </div>
        </v-col>
      </v-row>
    </v-form>

    <!-- Request New Scientific Domain Dialog -->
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
import api from '@/client/api'
import { useSnackbarStore } from '@/stores/snackbar'
import { rules, API_HOST, ORCID_AUTH_LINK } from '@/utils/final'
import { useRouter } from 'vue-router'
import { useDisplay } from 'vuetify/lib/composables/display'
import CaptchaWidget from '@/components/CaptchaWidget.vue'

export default {
  name: 'SignUp',
  components: { CaptchaWidget },

  data() {
    return {
      rules,
      API_HOST,
      mail: '',
      nom: '',
      prenom: '',
      pass: '',
      passVerif: '',
      role: null,
      orcidNumber: '',
      fieldOfResearch: [],
      fieldsOfResearch: [],
      showPassword: false,
      showVerifPassword: false,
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
    this.snackbar = useSnackbarStore()
    this.display = useDisplay()
  },

  computed: {
    mdAndDown() {
      return this.display?.mdAndDown?.value ?? false
    }
  },

  async mounted() {
    await this.loadResearchFields()

    const orcidNumberFromAuth = sessionStorage.getItem('orcidNumberFromAuth')
    if (orcidNumberFromAuth) {
      this.orcidNumber = orcidNumberFromAuth
      sessionStorage.removeItem('orcidNumberFromAuth')
      this.snackbar.trigger({
        message: 'ORCID number added successfully!',
        color: 'success',
        icon: 'mdi-check',
      })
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

    async loadResearchFields() {
      try {
        const response = await api.get('/api/category/all')
        if (response?.data?.categories) {
          this.fieldsOfResearch = response.data.categories
          this.fieldOfResearch = this.normalizeResearchFields(this.fieldOfResearch)
        } else {
          console.error('Failed to fetch scientific domains list')
        }
      } catch (error) {
        console.error('Failed to fetch scientific domains list', error)
      }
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
          message: `Requested domain: ${domainName}\nSource: SignUp`,
          userEmail: '',
          userId: '',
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

    async validateAndSend() {
      const validationResult = await this.$refs.formsignup?.validate()
      if (validationResult?.valid) {
        await this.sendSignUp()
      }
    },

    matchPassword() {
      return (val) => val === this.pass || 'Passwords do not match'
    },

    signupWithOrcid() {
      window.location.href = ORCID_AUTH_LINK
    },

    getOrcidNumber() {
      sessionStorage.setItem('orcidMode', 'getNumber')
      sessionStorage.setItem('returnToSignup', 'true')
      window.location.href = ORCID_AUTH_LINK
    },

    async sendSignUp() {
      try {
        const normalizedResearchFields = this.normalizeResearchFields(this.fieldOfResearch)
        const data = {
          firstname: this.prenom,
          name: this.nom,
          email: this.mail,
          password: this.pass,
          password_confirm: this.passVerif,
          role: this.role,
          orcidSub: this.orcidNumber,
          research_field: normalizedResearchFields,
        }
        const res = await api.post('/api/signup', data)
        if (res.status === 201) {
          this.snackbar.trigger({
            message: res.data.message,
            color: 'success',
            icon: 'mdi-check',
          })
        }
        this.router.push('/')
      } catch (e) {
        this.snackbar.trigger({
          message: e.response.data.error,
          color: 'error',
          icon: 'mdi-close',
        })
      }
    }
  }
}
</script>
