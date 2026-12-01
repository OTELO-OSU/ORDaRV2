<template>
  <v-btn icon @click="toggle" :title="title" class="mx-2" height="30" width="30">
    <v-icon>{{ currentIcon }}</v-icon>
  </v-btn>
</template>

<script setup>
import { onMounted, computed } from 'vue'
import { useTheme } from 'vuetify'

const theme = useTheme()

const current = computed(() => theme.global.name.value)

const currentIcon = computed(() => (current.value === 'dark' ? 'mdi-weather-night' : 'mdi-weather-sunny'))
const title = computed(() => (current.value === 'dark' ? 'Switch to light theme' : 'Switch to dark theme'))

function toggle() {
  const newName = current.value === 'dark' ? 'light' : 'dark'
  theme.change(newName)
  try { localStorage.setItem('theme', newName) } catch (e) {}
}

onMounted(() => {
  try {
    const saved = localStorage.getItem('theme')
    if (saved && (saved === 'light' || saved === 'dark') && saved !== current.value) {
      theme.change(saved)
    }
  } catch (e) {}
})
</script>

<style scoped>
.mx-2 {
  margin-left: 8px;
  margin-right: 8px;
  z-index: 100;
}
</style>
