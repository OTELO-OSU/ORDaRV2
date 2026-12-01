<template>
  <v-app class ="fill-height full-width" >
    <v-app-bar app elevation="2" height="64" class="navbar-custom">
      <router-link
        to="/"
        class="logo-link"
      >
        <v-img
          :src="logoUrl"
          alt="ORDaR v2 - Home"
          height="48"
          width="90"
          class="logo-navbar ml-2"
          contain
        ></v-img>
      </router-link>
      <span v-if="isLoggedIn" class="nav-avatar ml-2 ml-sm-4">
        <v-avatar color="white">
          {{userInitial}}
        </v-avatar>
      </span>
      
      <v-btn prepend-icon="mdi-school-outline" @click="this.$router.push('/tutorials')" text class="mr-2 d-none d-md-flex">
        Tutorials
      </v-btn>

      <v-spacer></v-spacer>

      <div v-if="isLoggedIn" class="d-none d-md-flex align-center">
        <v-btn prepend-icon="mdi-database-plus" @click="this.$router.push('/add-dataset')" text class="mr-2">
          Add Dataset
        </v-btn>
        <v-btn v-if="isAdmin" prepend-icon="mdi-shield-crown-outline" @click="adminRoute()" text class="mr-2">
          Admin
          <v-badge
            v-if="adminNotifications > 0"
            :content="adminNotifications"
            color="error"
            class="ml-3"
          ></v-badge>
        </v-btn>
        <v-btn v-if="isAdmin || isReviewer" prepend-icon="mdi-file-eye-outline" @click="reviewRoute()" text class="mr-2">
          Reviews
          <v-badge
            v-if="reviewNotifications > 0"
            :content="reviewNotifications"
            color="error"
            class="ml-3"
          ></v-badge>
        </v-btn>
         <v-btn prepend-icon="mdi-account-edit" @click="this.$router.push('/profile')" text class="mr-2">
          Profile
        </v-btn>
        <v-btn prepend-icon="mdi-logout" @click="logout" text class="mr-2">
          Logout
        </v-btn>
      </div>
      <div v-else class="d-none d-md-flex align-center">
        <v-btn prepend-icon="mdi-account-plus" @click="this.$router.push('/inscription')" text class="mr-2">
          Sign Up
        </v-btn>
        
        <v-btn prepend-icon="mdi-login" @click="this.$router.push('/login')" text class="mr-2">
          Login
        </v-btn>
      </div>

      <v-menu v-model="mobileMenu" location="bottom end" class="d-md-none">
        <template #activator="{ props }">
          <v-btn
            v-bind="props"
            icon="mdi-menu"
            variant="text"
            color="white"
            class="d-flex d-md-none"
            aria-label="Open navigation menu"
          ></v-btn>
        </template>

        <v-list density="compact" min-width="220">
          <v-list-item prepend-icon="mdi-school-outline" title="Tutorials" @click="goTo('/tutorials')"></v-list-item>

          <template v-if="isLoggedIn">
            <v-list-item prepend-icon="mdi-database-plus" title="Add Dataset" @click="goTo('/add-dataset')"></v-list-item>
            <v-list-item v-if="isAdmin" prepend-icon="mdi-shield-crown-outline" title="Admin" @click="adminRoute"></v-list-item>
            <v-list-item v-if="isAdmin || isReviewer" prepend-icon="mdi-file-eye-outline" title="Reviews" @click="reviewRoute"></v-list-item>
            <v-list-item prepend-icon="mdi-account-edit" title="Profile" @click="goTo('/profile')"></v-list-item>
            <v-list-item prepend-icon="mdi-logout" title="Logout" @click="logout"></v-list-item>
          </template>

          <template v-else>
            <v-list-item prepend-icon="mdi-account-plus" title="Sign Up" @click="goTo('/inscription')"></v-list-item>
            <v-list-item prepend-icon="mdi-login" title="Login" @click="goTo('/login')"></v-list-item>
          </template>
        </v-list>
      </v-menu>
    </v-app-bar>

    <v-main class="fill-height">
      <v-container class="d-flex justify-center pa-0">
        <slot ></slot>
      </v-container>
    </v-main>


    <!-- Chatbot Dialog -->
    <ChatbotDialog />

    <!-- Snackbar -->
    <v-snackbar
      v-model="snackbar.show"
      :color="snackbar.color"
      :timeout="snackbar.timeout"
      top
      right
    >
      <div class="d-flex align-center">
        <v-icon class="mr-2" v-if="snackbar.icon">{{ snackbar.icon }}</v-icon>
        {{ snackbar.message }}
      </div>
    </v-snackbar>

    <!-- Footer -->
    <v-footer app padless class="app-footer pa-0 ma-0">
      <v-container fluid class="footer-inner pa-0">
        <div class="theme-toggle-left">
          <ThemeToggle />
        </div>

        <v-row class="ma-0 pa-0" justify="center">
          <v-col cols="12" sm="10" md="8" lg="6" class="d-flex justify-center footer-center footer-links">
            <v-btn variant="text" color="white" to="/contact">Contact</v-btn>
            <v-divider vertical></v-divider>
            <v-btn variant="text" color="white" to="/terms">Terms of use</v-btn>
            <v-divider vertical></v-divider>
            <v-btn variant="text" color="white" to="/about">About</v-btn>
            <v-divider vertical></v-divider>
            <v-btn variant="text" color="white" to="/cookies">Cookies</v-btn>
          </v-col>
        </v-row>
      </v-container>
    </v-footer>

    <CookieConsentDialog />
  </v-app>
</template>

<script>
import logo from "@/assets/logo.png"
import { useAuthStore } from '@/stores/authStore'
import { useSnackbarStore } from '@/stores/snackbar'
import ThemeToggle from '@/components/ThemeToggle.vue'
import CookieConsentDialog from '@/components/CookieConsentDialog.vue'
import ChatbotDialog from '@/components/ChatbotDialog.vue'
import api from '@/client/api'

export default {
  name: "BaseLayout",
  components: { ThemeToggle, CookieConsentDialog, ChatbotDialog },
  data() {
    return {
      logoUrl: logo,
      reviewNotifications: 0,
      adminNotifications: 0,
      mobileMenu: false,
    }
  },
  computed: {
    // Access to authentication store
    authStore() {
      return useAuthStore()
    },
    // Access to snackbar store for global notifications
    snackbar() {
      return useSnackbarStore()
    },
    // Check if user is authenticated
    isLoggedIn() {
      return this.authStore.accessToken
    },
    userInitial() {
      const ini = this.authStore.user?.firstname[0] + this.authStore.user?.name[0] 
      return ini || ''
    },
    isAdmin() {
      return this.authStore.user?.roles?.includes('ROLE_ADMIN') || this.authStore.user?.roles?.includes('ROLE_RESTRICTED_ADMIN') || false
    },
    isReviewer() {
      return this.authStore.user?.roles?.includes('ROLE_REVIEWER') || false
    }

  },
  props: {
    pageTitle: {
      type: String,
      default: "ORDaRv2",
    },
  },
  mounted() {
    document.title = this.pageTitle
  },
  methods: {
    /**
     * Log out the user and redirect to login page
     * Clears authentication data and displays success message
     */
    logout() {
      api.post('/api/logout')
      this.mobileMenu = false
      this.reviewNotifications = 0
      this.adminNotifications = 0
      this.authStore.clear()
      this.$router.push('/login')
      this.snackbar.trigger({
        message: 'Logged out successfully',
        color: 'success',
        icon: 'mdi-logout',
      })
    },
    checkNotifications(){
      api.get('/api/headerNotifications')
      .then((response) => {
        if (window.location.pathname === '/administration') {
          this.adminNotifications = 0
          this.reviewNotifications = response.data.reviewNotifications || 0
        }
        else if (window.location.pathname === '/review') {
          this.reviewNotifications = 0
          this.adminNotifications = response.data.adminNotifications || 0
        }
        else {
          this.reviewNotifications = response.data.reviewNotifications || 0
          this.adminNotifications = response.data.adminNotifications || 0
        }
      })
      .catch((error) => {
        console.error('Error fetching notifications:', error)
      })
    },
    adminRoute() {
      this.mobileMenu = false
      this.adminNotifications = 0
      this.$router.push('/administration')
    },
    reviewRoute() {
      this.mobileMenu = false
      this.reviewNotifications = 0
      this.$router.push('/review')
    },
    goTo(path) {
      this.mobileMenu = false
      this.$router.push(path)
    }
  },

  watch: {
    // Watch for changes in authentication status to update notifications
    isLoggedIn: {
      handler() {
        if (this.isLoggedIn) {
          this.checkNotifications(this.authStore.user.id)
        }
      },
      immediate: true
    }
  }
}
</script>

<style scoped>
.navbar-custom :deep(.v-toolbar__content) {
  padding-left: 4px !important;
  padding-right: 4px !important;
}

.logo-link {
  display: inline-block;
  line-height: 0;
  text-decoration: none;
  margin: 0;
  padding: 0;
  max-width: 150px;
}

.logo-navbar {
  border-radius: 4px;
  max-height: 48px;
  max-width: 150px;
  width: 100%;
  filter: brightness(1.1);
  display: block;
}

.logo-navbar :deep(.v-img__img) {
  object-position: left center !important;
}

.logo-navbar :deep(.v-responsive__content) {
  display: flex;
  justify-content: flex-start;
  align-items: center;
}

.app-footer .v-btn {
  text-transform: none;
}

/* Position ThemeToggle on the left while keeping center content centered */
.app-footer .footer-inner {
  position: relative;
}

.app-footer .theme-toggle-left {
  position: absolute;
  left: 12px;
  top: 50%;
  transform: translateY(-50%);
  display: flex;
  align-items: center;
}

.app-footer .footer-center {
  width: 100%;
  pointer-events: auto;
}

.app-footer .footer-links {
  flex-wrap: wrap;
  align-items: center;
}

@media (max-width: 600px) {
  .logo-link {
    max-width: 120px;
  }

  .logo-navbar {
    max-height: 40px;
    max-width: 120px;
  }

  .nav-avatar {
    margin-left: 6px !important;
  }

  .app-footer {
    min-height: 56px;
  }

  .app-footer .footer-links :deep(.v-btn) {
    min-width: auto;
    padding: 0 8px;
    font-size: 0.78rem;
  }

  .app-footer .footer-divider {
    display: none;
  }
}
</style>
