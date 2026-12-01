<template>
  <v-dialog v-model="isOpen" max-width="700px" persistent>
    <v-card>
      <v-card-title class="text-h6 d-flex justify-center">
        <v-icon class="mr-2" color="primary">mdi-cookie</v-icon>
        Cookie Preferences
      </v-card-title>
      <v-divider></v-divider>
      <v-card-text class="pt-3">
        <p class="mb-3">
          We use cookies to keep this website working properly.
        </p>
        <p class="mb-0">
          You need to accept these cookies to use the site.
        </p>
        <v-list class="mt-4">
          <v-list-item>
            <div class="font-weight-medium">Authentification cookies</div>
            <div class="text-body-2 text-medium-emphasis" style="white-space: normal;">
              These cookies are necessary to keep you logged in.
            </div>
          </v-list-item>
          <v-list-item>
            <div class="font-weight-medium">Search history</div>
            <div class="text-body-2 text-medium-emphasis" style="white-space: normal;">
              We store your search history to give you the possibility to restart a search. You can delete your history in the history tab of the home page.
            </div>
          </v-list-item>
          <v-list-item>
            <div class="font-weight-medium">Personal id</div>
            <div class="text-body-2 text-medium-emphasis" style="white-space: normal;">
              We use a random token to trace if you have already seen a dataset. It is only used for the viewing statistic of the datasets.
            </div>
          </v-list-item>
          <v-list-item>
            <div class="font-weight-medium">Theme preference</div>
            <div class="text-body-2 text-medium-emphasis" style="white-space: normal;">
              We store your theme preference (light/dark) in a cookie to provide a consistent experience across sessions.
            </div>
          </v-list-item>
        </v-list>
      </v-card-text>
      <v-divider></v-divider>
      <v-spacer></v-spacer>
      <v-card-actions class="pa-4">
        <v-btn variant="text" color="primary" to="/contact">
          Contact us
        </v-btn>
        <v-btn color="primary" @click="acceptCookies">
          Accept
        </v-btn>
      </v-card-actions>
    </v-card>
  </v-dialog>
</template>

<script>
export default {
  name: 'CookieConsentDialog',
  data() {
    return {
      isOpen: false,
      cookieName: 'ordar_cookie_consent',
      cookieOpenRoutes: ['/contact']
    }
  },
  mounted() {
    this.updateVisibility()
    window.addEventListener('cookie-consent-changed', this.updateVisibility)
  },
  beforeUnmount() {
    window.removeEventListener('cookie-consent-changed', this.updateVisibility)
  },
  watch: {
    '$route.path'() {
      this.updateVisibility()
    }
  },
  methods: {
    acceptCookies() {
      this.setCookie(this.cookieName, 'accepted', 365)
      this.isOpen = false
      window.dispatchEvent(new Event('cookie-consent-changed'))
    },
    updateVisibility() {
      const hasConsent = this.getCookie(this.cookieName) === 'accepted'
      const currentPath = String(this.$route?.path || '').toLowerCase()
      const isOpenRoute = this.cookieOpenRoutes.includes(currentPath)
      this.isOpen = !hasConsent && !isOpenRoute
    },
    getCookie(name) {
      const prefix = `${name}=`
      const entries = document.cookie.split(';')
      for (let i = 0; i < entries.length; i += 1) {
        const cookie = entries[i].trim()
        if (cookie.startsWith(prefix)) return decodeURIComponent(cookie.substring(prefix.length))
      }
      return null
    },
    setCookie(name, value, days) {
      const maxAge = days * 24 * 60 * 60
      document.cookie = `${name}=${encodeURIComponent(value)}; max-age=${maxAge}; path=/; SameSite=Lax`
    }
  }
}
</script>