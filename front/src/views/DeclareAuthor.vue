<template>
    <v-container fluid class="py-8" justify="center">
      <v-card-title class="text-h4 text-center">
        <v-icon class="me-2">mdi-help-rhombus-outline</v-icon>
        <b>Add author</b>
      </v-card-title>
      <v-card-subtitle class="text-center mb-4">
        Declare {{ name ? name.replace(/\+/g, ' ') : userId }} as author of your dataset.
      </v-card-subtitle>
      
      <v-card >
        <!-- Success State -->
        <div v-if="isAuthor" class="mb-2">
          <v-card-title>Are you sure you want to declare {{ name ? name.replace(/\+/g, ' ') : userId }} as author of your dataset ?</v-card-title>
          <v-card-subtitle class="mb-6">This user will have full ownership rights over the dataset. Your rights will not change.</v-card-subtitle>
          <div class="d-flex justify-center">
            <v-btn color="primary" @click.prevent="addAuthor">Declare as Author</v-btn>
          </div>
          <v-card-title>You can send a message if needed</v-card-title>
          <v-card-subtitle class="mb-6">The user will need to make a new request. They will not be able to directly reply to your message.</v-card-subtitle>
          <div class="d-flex justify-center">
            <v-btn color="primary" @click.prevent="SendMessageDialog=true">Send Message</v-btn>
          </div>
        </div>

        <!-- Error State -->
        <div v-else class="text-center mb-2">
          <v-card-title>
            <v-icon size="64" color="error" class="mb-4">mdi-alert-circle</v-icon>
            Verification Failed
          </v-card-title>
          <v-card-subtitle class="mb-6"> You are not the author of this dataset: You can close this page.</v-card-subtitle>
        </div>
      </v-card>

      <!-- Send Message Dialog -->
      <v-dialog v-model="SendMessageDialog" max-width="700">
        <v-card>
          <v-card-title class="d-flex justify-center">
            <v-icon class="mr-2">mdi-email</v-icon>
            Send a message to {{ name ? name.replace(/\+/g, ' ') : userId }}
          </v-card-title>
          <v-divider></v-divider>
          <v-card-text>
            <v-textarea v-model="messageContent" label="Message" rows="4" hide-details="auto"></v-textarea>
            <captcha-widget ref="captchaWidget" class="mt-2" v-model="altchaPayload"></captcha-widget>
          </v-card-text>
          <v-divider></v-divider>
          <v-card-actions>
            <v-spacer></v-spacer>
            <v-btn variant="text" @click="SendMessageDialog = false">Cancel</v-btn>
            <v-btn color="primary" @click="sendMessage">Send</v-btn>
          </v-card-actions>
        </v-card>
      </v-dialog>
    </v-container>
</template>

<script>
import { useAuthStore } from '@/stores/authStore'
import { useSnackbarStore } from '@/stores/snackbar'
import api from '@/client/api'
import CaptchaWidget from '@/components/CaptchaWidget.vue'

export default {
  name: 'DeclareAuthor',
  props: { doiPrefix: { type: [String, Number]}, doiSuffix: { type: [String, Number], required: true }, userId: { type: [String, Number], required: true }, name: { type: String, required: false } },
  components: {CaptchaWidget},
  data() {
    return {
      loading: true,
      isAuthor: false,
      datasetId: this.doiPrefix + '/' + this.doiSuffix,
      SendMessageDialog: false,
      messageContent: '',
      altchaPayload: null,
    }
  },
  created() {
    this.authStore = useAuthStore()
    this.snackbar = useSnackbarStore()
  },
  methods: {
    sendMessage(){
      if (!this.altchaPayload) {
        this.snackbar.trigger({ message: 'Please complete the captcha before sending your message.', color: 'error' })
        return
      }
      api.post('/api/message/request', { authorId: this.userId, datasetId: this.datasetId, message: this.messageContent, userEmail: this.authStore.user?.email, type: 'authorship_request',  altcha: this.altchaPayload  })
        .then(() => {
          this.snackbar.trigger({ message: 'Message sent successfully', color: 'success', icon: 'mdi-check' })
          this.SendMessageDialog = false
          this.$router.push({ path: `/data/show/${this.datasetId}` })
        })
        .catch(err => {
          console.error('Failed to send message', err)
          this.snackbar.trigger({ message: 'Failed to send message', color: 'error', icon: 'mdi-close' })
        })
      this.altchaPayload = null 
      this.$refs.captchaWidget?.reset?.()
    },

    async loadIsAuthor() {
     this.loading = true
        if (this.authStore.user.roles.includes('admin')) {
          this.isAuthor = true
          this.loading = false
          return
        }
        const res = await api.get(`/api/data/isAuthor`, { params: { datasetId: this.datasetId, userId: this.authStore.user?.id } })
        if (res.status !== 200){
          this.isAuthor = false
          this.loading=false
          this.snackbar.trigger(message="Could not find our if you are the author of the dataset.", color="error")
        }
        else {
          this.isAuthor = res.data.isAuthor
          this.loading = false
        } 
    },

    notify(message, color, icon) {
      this.snackbar.trigger({ message, color, icon })
    },

    async addAuthor() {
      if (!this.isAuthor || !this.datasetId) return
      try {
        await api.post('/api/data/addAuthor', { datasetDoi: this.datasetId, userId: this.userId })
        this.notify('User declared as author', 'success', 'mdi-check')
        this.$router.push({ path: `/data/show/${this.datasetId}` })
      } catch (err) {
        console.error('Failed to declare author', err)
        this.notify('Failed to declare author', 'error', 'mdi-close')
      }
    }
  },
  mounted() {
    this.loadIsAuthor()
  }
}
</script>