<!--
  Root component of the application
  Wraps all views in BaseLayout and renders the current route view
-->

<template>
  <base-layout>
    <div class="route-shell pa-2 pa-sm-4 pa-md-5">
      <router-view :key="$route.fullPath" />
    </div>
  </base-layout>
</template>

<script>
import BaseLayout from '@/components/BaseLayout.vue'

export default {
  components: {
    BaseLayout,
  },
}
</script>

<style scoped>
.route-shell {
  width: 100%;
  max-width: 1500px;
  margin: 0 auto;
  box-sizing: border-box;
}
</style>
