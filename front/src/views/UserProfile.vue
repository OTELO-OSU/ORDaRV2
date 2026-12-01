<template>
  <v-container fluid class="py-8">
    <v-card-title class="text-h4 text-center">
      <v-icon class="me-2">mdi-text-account</v-icon>
      <b>My Profile</b>
    </v-card-title>
    <v-card-subtitle class="text-center mb-4">
      Manage your personal information, account settings, and view your datasets and subscriptions
    </v-card-subtitle>
    <v-row>
      <v-col cols="12">
        <v-expansion-panels variant="popout" v-model="notCompleted" >
          <v-expansion-panel value="Profile">
            <v-expansion-panel-title class="text-h5">
              <v-icon class="mr-2" color="orange-darken-4">mdi-account-edit</v-icon>
              <v-card-title>Profile</v-card-title>
              <v-card-subtitle>Edit your personal information and manage your account settings</v-card-subtitle>
            </v-expansion-panel-title>
            
            <v-expansion-panel-text>
              <!-- Loading state -->
              <v-progress-linear v-if="loading" indeterminate class="mb-4"></v-progress-linear>

                <!-- User information form -->
                <v-form ref="form" @submit.prevent="saveChanges">
                  <!-- Email (read-only) -->
                  <v-text-field
                    v-model="formData.email"
                    label="Email"
                    prepend-inner-icon="mdi-email"
                    readonly
                    disabled
                    hint="Email cannot be changed"
                    class="mb-4"
                  ></v-text-field>

                  <!-- First Name -->
                  <v-text-field
                    v-model="formData.firstname"
                    label="First Name"
                    prepend-inner-icon="mdi-account"
                    :rules="[rules.required(), rules.safeCharacters()]"
                    required
                    class="mb-4"
                  ></v-text-field>

                  <!-- Last Name -->
                  <v-text-field
                    v-model="formData.lastname"
                    label="Last Name"
                    prepend-inner-icon="mdi-account"
                    :rules="[rules.required(), rules.safeCharacters()]"
                    required
                    class="mb-4"
                  ></v-text-field>

                  <!-- ORCID Number -->
                  <div v-if="!formData.orcidNumber" class="text-subtitle-2 mb-2 font-weight-medium text-red">Your orcid number is missing: you will not be able to create a dataset</div>
                  <div class="d-flex align-center mb-4">
                    <v-text-field
                      v-model="formData.orcidNumber"
                      label="ORCID Number"
                      prepend-inner-icon="mdi-alpha-o-circle"
                      placeholder="0000-0000-0000-0000"
                      readonly
                      disabled
                      persistent-hint
                      :rules="[rules.orcdi(), rules.safeCharacters()]"
                    ></v-text-field>
                    <v-btn
                      v-if="!formData.orcidNumber"
                      size="small"
                      color="primary"
                      class="ml-2 mb-4"
                      @click="getOrcidNumber"
                    >
                      Get from ORCID
                    </v-btn>
                  </div>

                  <!-- Institution -->
                  <div v-if="formData.institution === '' && formData.orcidNumber" class="text-subtitle-2 mb-2 font-weight-medium text-red">Your institution is missing: you will not be able to create a dataset</div>
                  <div class="d-flex justify-space-between align-center mb-4">
                    <InstitutionTreeSelect
                      v-model="formData.institution"
                      :tree="institutionsTree"
                      :label="'Institution'"
                      :required="false"
                      class="mb-4"
                    />
                    <v-btn variant="text"  size="small" title="Request a new entity" class="mb-4"
                      @click.stop="showEntityDialog=true">
                      <v-icon size="small">mdi-help-circle</v-icon>
                    </v-btn>
                  </div>

                  <!-- Field of Research -->
                  <v-autocomplete
                    v-model="formData.fieldOfResearch"
                    label="Field of Research"
                    :items="fieldsOfResearch"
                    item-title="name"
                    item-value="id"
                    prepend-inner-icon="mdi-beaker"
                    :rules="[rules.required()]"
                    required
                    multiple
                    chips
                    class="mb-4"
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
                  </v-autocomplete>

                  <!-- Roles (read-only) -->
                  <v-row class="mb-4">
                    <v-col cols="12">
                      <div class="text-subtitle-2 mb-2">Role</div>
                      <div v-if="formattedRoles.length === 0" class="text-subtitle-2 font-italic text-red">
                        No role assigned
                        <v-icon color="error">mdi-close-circle</v-icon>
                      </div>
                      <div v-else class="d-flex flex-wrap gap-2">
                        <v-chip
                          v-for="role in formattedRoles"
                          :key="role"
                          size="small"
                          :color="role.toLowerCase().includes('admin') ? 'error' : 'primary'"
                          text-color="white"
                        >
                          {{ role==='restricted_admin' ? 'scientific officer' : role==='researcher' ? 'user' : role }}
                        </v-chip>
                      </div>
                    </v-col>
                  </v-row>

                  <!-- Email Verification Status -->
                  <v-row class="mb-4">
                    <v-col cols="12">
                      <div class="text-subtitle-2 mb-2">Email Verified</div>
                      <div class="d-flex align-center">
                        <v-icon
                          :color="formData.mailValidation ? 'success' : 'error'"
                          :icon="formData.mailValidation ? 'mdi-check-circle' : 'mdi-close-circle'"
                          class="mr-2"
                        ></v-icon>
                        <span>{{ formData.mailValidation ? 'Verified' : 'Not Verified' }}</span>
                      </div>
                    </v-col>
                  </v-row>

                  <!-- Admin Approval Status -->
                  <v-row class="mb-6">
                    <v-col cols="12">
                      <div class="text-subtitle-2 mb-2">Admin Approval</div>
                      <div class="d-flex align-center">
                        <v-icon
                          :color="isAdminApproved ? 'success' : 'warning'"
                          :icon="isAdminApproved ? 'mdi-check-circle' : 'mdi-clock-outline'"
                          class="mr-2"
                        ></v-icon>
                        <span>{{ isAdminApproved ? 'Approved' : 'Pending Approval' }}</span>
                      </div>
                    </v-col>
                  </v-row>

                  <!-- Divider -->
                  <v-divider class="my-4"></v-divider>

                  <!-- Action Buttons -->
                  <div class="d-flex gap-2">
                    <v-btn
                      color="primary"
                      :loading="saving"
                      @click="saveChanges"
                      prepend-icon="mdi-content-save"
                    >
                      Save Changes
                    </v-btn>
                    <v-btn
                      color="secondary"
                      variant="tonal"
                      @click="resetForm"
                      prepend-icon="mdi-refresh"
                    >
                      Reset
                    </v-btn>
                    <v-btn
                      color="warning"
                      variant="tonal"
                      :to="{ name: 'PasswordReset' }"
                      prepend-icon="mdi-lock-reset"
                      v-if="hasPassword"
                    >
                      reset your password
                    </v-btn>
                    <v-btn
                      v-if="!isOrcidLinked"
                      color="primary"
                      prepend-icon="mdi-link-variant"
                      :loading="linkingOrcid"
                      @click="linkOrcidAccount"
                    >
                      Link ORCID Account
                    </v-btn>
                    <v-btn
                      v-else
                      color="error"
                      prepend-icon="mdi-link-variant-off"
                      :loading="linkingOrcid"
                      @click="unlinkOrcidAccount"
                    >
                      Unlink ORCID Account
                    </v-btn>
                  </div>
                </v-form>
              </v-expansion-panel-text>
          </v-expansion-panel>
          
        <!-- Your datasets panel-->    
        <v-expansion-panel >
          <v-expansion-panel-title class="text-h5">
            <v-icon class="mr-2" color="yellow-darken-3">mdi-database</v-icon>
            <v-card-title>My Datasets</v-card-title>
            <v-card-subtitle>You can view and modify your datasets here</v-card-subtitle>
          </v-expansion-panel-title>
          <v-expansion-panel-text>
            <v-card-text class="pt-6">
              <!-- Loading State -->
              <v-row v-if="loadingDatasets" justify="center">
                <v-col cols="12" class="text-center">
                  <v-progress-circular
                    indeterminate
                    color="primary"
                    size="64"
                  ></v-progress-circular>
                  <p class="mt-4">Loading...</p>
                </v-col>
              </v-row>

              <!-- No Results State -->
              <v-row v-else-if="flattenedResults.length === 0" justify="center">
                <v-col cols="12" class="text-center">
                  <v-alert type="warning" variant="tonal" class="mb-4">
                    <v-icon size="large" class="mb-2">mdi-magnify-close</v-icon>
                    <div>
                      <div class="text-h6">You have no dataset uploaded.</div>
                      <div>Try to upload one.</div>
                    </div>
                  </v-alert>
                </v-col>
              </v-row>

              <!-- Results Table -->
              <v-row v-else>
                <v-col cols="12">
                  <v-text-field
                    v-model="searchDatasets"
                    label="Search datasets..."
                    prepend-inner-icon="mdi-magnify"
                    clearable
                  ></v-text-field>
                  <v-data-table
                    :headers="headers"
                    :items="filteredResults"
                    v-model:sort-by="sortBy"
                    class="elevation-1"
                    item-key="id"
                  >
                    <!-- Categories Column -->
                    <template #item.categories="{ item }">
                      <v-chip
                        v-for="category in item.categories"
                        :key="category"
                        size="small"
                        class="mr-1"
                      >
                        {{ category }}
                      </v-chip>
                      <span v-if="item.categories.length === 0">-</span>
                    </template>

                    <!-- Title Column -->
                    <template #item.title="{ item }">
                      {{ item.title.length > 100 ? item.title.slice(0, 100) + '...' : item.title }}
                    </template>

                    <!-- DOI Column -->
                    <template #item.doi="{ item }">
                      {{ item.doi }}
                    </template>

                    <!-- Created Date Column -->
                    <template #item.createdAtSort="{ item }">
                      {{ item.createdAtLabel }}
                    </template>

                    <!-- Access Type Column -->
                    <template #item.accessType="{ item }">
                      <v-icon :color="item.accessType !== 'Open' ? item.accessType !== 'Embargo' ? 'error' : 'warning' : 'success'">
                        {{ item.accessType !== 'Open' ? item.accessType !== 'Embargo' ? 'mdi-lock' : 'mdi-lock-open' : 'mdi-lock-open-variant' }}
                      </v-icon>
                    </template>

                    <!-- Review Status Column -->
                    <template #item.reviewStatus="{ item }">
                      <div v-if="item.reviewStatus != null" style="display: flex; justify-content: flex-start;">
                        <img
                          v-if = "item.reviewStatus == true"
                          title="dataset was peer reviewed"
                          height="21"
                          :src="Rlogo">
                        </img>
                        <span v-else class="text-subtitle-2 font-italic">Not reviewed</span>
                      </div>
                    </template>

                    <!-- Shared Access Column -->
                    <template #item.shared="{ item }">
                      <v-icon v-if="item.shared" color="success">mdi-account-multiple-check</v-icon>
                      <v-icon v-else>mdi-cancel</v-icon>
                    </template>

                    <!-- Action Column (Select Button) -->
                    <template #item.actions="{ item }">
                      <v-btn
                        size="small"
                        color="primary"
                        variant="outlined"
                        @click="goToModifyDataset(item.id)"
                      >
                        <v-icon size="small" class="mr-1">mdi-pencil</v-icon>
                      </v-btn>
                      <v-btn
                        size="small"
                        color="primary"
                        variant="outlined"
                        @click="goToDetail(item.doi)"
                      >
                        <v-icon size="small" class="mr-1">mdi-eye</v-icon>
                      </v-btn>
                      <v-btn
                        v-if="item.doi.includes('DRAFT')"
                        size="small"
                        color="error"
                        variant="outlined"
                        @click="deleteId=item.id; deleteConfirmationDialog = true"
                      >
                        <v-icon size="small" color="error">mdi-delete</v-icon>
                      </v-btn>
                      <v-btn 
                        v-else
                        size="small"
                        color="warning"
                        variant="outlined"
                        @click="manageAccessDialog = true; displayID = item.id; manageAccess(item.id)"
                      >
                        <v-icon size="small" class="mr-1">mdi-lock-open-alert</v-icon>
                        Manage Access
                      </v-btn>
                    </template>

                  </v-data-table>
                </v-col>
              </v-row>
              <v-btn
                size="small"
                color="primary"
                variant="outlined"
                class="mt-4"
                prepend-icon="mdi-magnify-plus-outline"
                title="Find more datasets that could be related to you."
                @click="findMoreDataset"
              >
                Find more Dataset
              </v-btn>
            </v-card-text>
          </v-expansion-panel-text>  
        </v-expansion-panel>

        <!-- Subscription management -->
        <v-expansion-panel >
          <v-expansion-panel-title class="text-h5">
            <v-icon class="mr-2" color="rgba(3, 188, 97, 0.7)">mdi-bell</v-icon>
            <v-card-title>Subscriptions</v-card-title>
            <v-card-subtitle>You can add or remove any author or domain subscription</v-card-subtitle>
          </v-expansion-panel-title>
          <v-expansion-panel-text>
            <!-- Search bar -->
            <v-text-field
              v-if="subscriptions.length > 0"
              v-model="search"
              prepend-inner-icon="mdi-magnify"
              label="Search subscriptions..."
              clearable
            ></v-text-field>
            <!-- data table (title, type, action:show/remove) -->
            <v-data-table
              v-if="subscriptions.length > 0"
              :headers="headersSub"
              :items="filteredSubscriptions"
              v-model:sort-by="sortBy"
              class="elevation-1"
              item-key="id"
            >
              <template #item.action="{ item }">
                <v-btn
                v-if="item.type === 'author'"
                  size="small"
                  color="primary"
                  variant="outlined"
                  @click="goToAuthor(item.id)"
                >
                  <v-icon size="small" class="mr-1">mdi-eye</v-icon>
                </v-btn>
                <v-btn
                v-if="item.type === 'domain'"
                  size="small"
                  color="primary"
                  variant="outlined"
                  @click="categorySearch(item.title)"
                >
                  <v-icon size="small" class="mr-1">mdi-eye</v-icon>
                </v-btn>
                <v-btn
                  size="small"
                  color="error"
                  variant="outlined"                  
                  @click="unsubscribe(item)"
                >
                  <v-icon size="small" class="mr-1">mdi-bell-off</v-icon>
                </v-btn>
              </template>
            </v-data-table>
            <p v-else class="text-subtitle-2 font-italic">You have no subscription yet.</p>
            <!-- add btn (dialog with menue with two type for author and domain) -->
            <v-btn
              size="small"
              color="primary"
              variant="outlined"
              class="mt-4"
              @click="showAddSubscriptionDialog = true"
            >
              <v-icon size="small" class="mr-1">mdi-plus</v-icon>
              Add Subscription
            </v-btn>
            <v-btn
              size="small"
              color="primary"
              variant="outlined"
              class="mt-4 ml-2"
              @click="showSubscribers"
            >
              <v-icon size="small" class="mr-1">mdi-account-eye-outline</v-icon>
              See Subscribers
            </v-btn>
          </v-expansion-panel-text>
        </v-expansion-panel>
        </v-expansion-panels>
      </v-col>
    </v-row>
    </v-container>

    <!-- Delete Confirmation Dialog -->
    <v-dialog v-model="deleteConfirmationDialog" max-width="400">
      <v-card>
        <v-card-title class="d-flex justify-center">
          <v-icon classe="mr-2">mdi-delete</v-icon>
          Confirm Deletion
        </v-card-title>
        <v-divider></v-divider>
        <v-card-text>
          <div>Are you sure you want to delete this draft?</div>
        </v-card-text>
        <v-divider></v-divider>
        <v-card-actions>
          <v-spacer></v-spacer>
          <v-btn variant="text" @click="deleteConfirmationDialog = false">Cancel</v-btn>
          <v-btn color="error" :loading="deleteLoading" @click="deleteDataset(deleteId)">Delete</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- Add Subscription Dialog -->
    <v-dialog v-model="showAddSubscriptionDialog" max-width="700">
      <v-card>
        <v-card-title class="d-flex justify-center">
          <v-icon class="mr-2">mdi-bell</v-icon>
          Add Subscription
        </v-card-title>
        <v-divider></v-divider>
        <v-card-text>
          <v-select
            v-model="newSubscriptionType"
            :items="['author', 'domain']"
            label="Subscription Type"
            required
          ></v-select>
          <v-autocomplete v-if="newSubscriptionType === 'author'"
            v-model="newSubscriptionAuthor"
            :items="possibleAuthors"
            item-title="name"
            item-value="id"
            return-object
            no-filter
            clearable
            :loading="loadingAuthors"
            label="Author Name"
            placeholder="Type at least 2 characters..."
            :no-data-text="authorSearch.length >= 2 ? 'No author found' : 'Type at least 2 characters to search'"
            required
            hide-details="auto"
            @update:search="onAuthorSearch"
          >
            <template #item="{ props, item }">
              <v-list-item v-bind="props" :title="item.raw.name" :subtitle="item.raw.subtitle"></v-list-item>
            </template>
          </v-autocomplete>
          <v-autocomplete v-else-if="newSubscriptionType === 'domain'"
            v-model="newSubscriptionTitle"
            :items="fieldsOfResearch"
            item-title="name"
            item-value="name"
            label="Domain"
            required
            hide-details="auto"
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
          </v-autocomplete>
        </v-card-text>
        <v-divider></v-divider>
        <v-card-actions>
          <v-spacer></v-spacer>
          <v-btn variant="text" @click="showAddSubscriptionDialog = false">Cancel</v-btn>
          <v-btn color="primary" @click="addSubscription">Add</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- Subscribers Dialog -->
    <v-dialog v-model="showSubscribersDialog" max-width="400">
      <v-card>
        <v-card-title class="d-flex justify-center">
          <v-icon class="mr-2">mdi-account-multiple</v-icon>
          Your Subscribers ({{ subscribers.length }})
        </v-card-title>
        <v-divider></v-divider>
        <v-card-text style="max-height: 300px; overflow-y: auto;">
          <v-list v-if="subscribers.length > 0">
            <v-list-item v-for="sub in subscribers" :key="sub.id" @click="this.$router.push({ name: 'AuthorPage', params: { id: sub.id } })">
              <template #prepend>
                <v-icon>mdi-account</v-icon>
              </template>
              <v-list-item-title>{{ sub.name }}</v-list-item-title>
            </v-list-item>
          </v-list>
          <p v-else class="text-subtitle-2 font-italic">You have no subscribers yet.</p>
        </v-card-text>
        <v-divider></v-divider>
        <v-card-actions>
          <v-spacer></v-spacer>
          <v-btn variant="text" @click="showSubscribersDialog = false">Close</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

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
          <v-text-field 
            v-model="requestedScientificDomain" 
            label="Scientific domain name"
            prepend-inner-icon="mdi-flask" 
            :rules="[rules.required(), rules.safeCharacters()]"
            hide-details="auto">
          </v-text-field>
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

    <!-- Related Datasets Dialog -->
    <v-dialog v-model="showRelatedDatasetsDialog" max-width="1200">
      <v-card>
        <v-card-title class="d-flex justify-center">
          <v-icon class="mr-2">mdi-database</v-icon>
          Related Datasets
        </v-card-title>
        <v-divider></v-divider>
        <v-card-text>
          <!-- Loading State -->
          <v-progress-linear v-if="loadingRelatedDatasets && !hasSearchedRelated" indeterminate class="mb-4"></v-progress-linear>
          
          <!-- No Results State -->
          <v-alert v-else-if="hasSearchedRelated && relatedDatasets.length === 0" type="info" variant="tonal" class="mb-4">
            <div>
              <div class="text-h6">No related datasets found.</div>
              <div>Try searching for datasets manually.</div>
            </div>
          </v-alert>

          <!-- Results Table -->
          <v-data-table-server
            v-if="!(hasSearchedRelated && relatedDatasets.length === 0)"
            :headers="[
              { title: 'Title', key: 'title', sortable: true },
              { title: 'Author(s)', key: 'authors', sortable: false },
              { title: 'Categories', key: 'categories', sortable: false },
              { title: 'DOI', key: 'doi', sortable: false },
              { title: 'Creation Date', key: 'createdAtSort', sortable: true },
              { title: 'Actions', key: 'action', sortable: false, align: 'start' },
            ]"
            :items="relatedDatasetsTableItems"
            :items-length="relatedTotal"
            :loading="loadingRelatedDatasets"
            v-model:page="relatedPage"
            v-model:items-per-page="relatedPageSize"
            v-model:sort-by="relatedSortBy"
            item-key="id"
            class="elevation-1"
            @update:options="fetchRelatedDatasets"
          >
            <!-- Title Column-->
            <template #item.title="{ item }">
              {{ item.title.length > 100 ? item.title.slice(0, 100) + '...' : item.title }}
            </template>

            <!-- Authors Column -->
            <template #item.authors="{ item }">
              {{ item.authors?.join(', ') || '-' }}
            </template>

            <!-- Categories Column -->
            <template #item.categories="{ item }">
              <v-chip
                v-for="category in item.categories"
                :key="category"
                size="small"
                class="mr-1"
              >
                {{ category }}
              </v-chip>
              <span v-if="item.categories.length === 0">-</span>
            </template>

            <!-- Created Date Column -->
            <template #item.createdAtSort="{ item }">
              {{ item.createdAtLabel }}
            </template>

            <!-- Action Column -->
            <template #item.action="{ item }">
              <v-btn
                size="small"
                color="primary"
                variant="outlined"
                @click="openDatasetInNewTab(item.doi)"
              >
                <v-icon size="small" class="mr-1">mdi-open-in-new</v-icon>
                Open in New Tab
              </v-btn>
              <v-btn
                size="small"
                color="primary"
                variant="outlined"
                class="ml-2"
                @click="openRequestAccessDialog(item)"
              >
                <v-icon size="small" class="mr-1">mdi-lock-open-outline</v-icon>
                Request Access
              </v-btn>
            </template>
          </v-data-table-server>
        </v-card-text>
        <v-divider></v-divider>
        <v-card-actions>
          <v-spacer></v-spacer>
          <v-btn variant="text" @click="showRelatedDatasetsDialog = false">Close</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- Request Access Dialog -->
    <v-dialog v-model="showAccessRequestDialog" max-width="700">
      <v-card>
        <v-card-title class="d-flex justify-center">
          <v-icon class="mr-2">mdi-chat-question-outline</v-icon>
          Request Access To Dataset
        </v-card-title>
        <v-divider></v-divider>
        <v-card-text>
          <v-textarea
            v-model="accessRequestMessage"
            hide-details="auto"
            :label="`Message owner of: ${selectedDatasetForAccessRequest?.title}`"
            placeholder="Explain why you need access to this dataset..."
            rows="4"
            auto-grow
            :rules="[rules.required(), rules.safeCharacters()]"
          ></v-textarea>
        </v-card-text>
        <v-divider></v-divider>
        <v-card-actions>
          <v-spacer></v-spacer>
          <v-btn variant="text" @click="showAccessRequestDialog=false">Cancel</v-btn>
          <v-btn color="primary" @click="submitAccessRequest">Send</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- Manage Access Dialog -->
    <v-dialog v-model="manageAccessDialog" max-width="700">
      <v-card>
        <v-card-title class="d-flex justify-center">
          <v-icon class="mr-2">mdi-account-circle</v-icon>
          Manage Access
        </v-card-title>
        <v-divider></v-divider>
        <v-card-text>
          <b v-if="accessListDisplay.usersWithAccess.length > 0">ORDAR users with access to your dataset:</b>
          <v-list>
            <v-list-item v-for="user in accessListDisplay.usersWithAccess" :key="user.id"
              prepend-icon="mdi-circle-small"
            >
              <span style="display:inline-flex; align-items:center; gap:8px;">
                <span>{{user.name}}</span>
                <v-btn size="x-small" v-if="user.id" @click="this.$router.push({ name: 'AuthorPage', params: { id: user.id } })" icon="mdi-account"></v-btn>
                <v-btn size="x-small" icon="mdi-close" color="error" @click="revokeAccess(user.id)" title="Revoke access for this user"></v-btn>
              </span>
              </v-list-item>
          </v-list>
          <b v-if="accessListDisplay.emailsWithAccess.length > 0">Others with access to your dataset:</b>
          <v-list>
            <v-list-item v-for="user in accessListDisplay.emailsWithAccess" :key="user.id"
              prepend-icon="mdi-circle-small"
            >
              <span style="display:inline-flex; align-items:center; gap:8px;">
                <span>{{user.name}}</span>
                <v-btn size="x-small" icon="mdi-close" color="error" @click="revokeAccess(user.name)" title="Revoke access for this user"></v-btn>
              </span>
              </v-list-item>
          </v-list>
          <b v-if="accessListDisplay.tokenLink.length > 0">Link to give access to your dataset:</b>
          <v-list>
            <v-list-item v-for="user in accessListDisplay.tokenLink" :key="user.id"
              prepend-icon="mdi-circle-small"
            >
              <span style="display:inline-flex; align-items:center; gap:8px;">
                <span>{{user.name}}</span>
                <v-btn size="x-small" icon="mdi-close" color="error" @click="revokeAccess(user.name)" title="Revoke access for this user or token"></v-btn>
              </span>
              </v-list-item>
          </v-list>
          <b v-if="accessListDisplay.emailsWithAccess.length === 0 && accessListDisplay.usersWithAccess.length === 0 && accessListDisplay.tokenLink.length === 0">No one has access to your dataset.</b>
        </v-card-text>
        <v-divider></v-divider>
        <v-card-actions>
          <v-spacer></v-spacer>
          <v-btn variant="text" @click="manageAccessDialog=false; displayID = null; accessListDisplay = { usersWithAccess: [], emailsWithAccess: [], tokenLink: [] }">Close</v-btn>
          <v-btn color="primary" @click="createTokenDialog=true">Create new access link</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- Create Access Token Dialog -->
    <v-dialog v-model="createTokenDialog" max-width="700">
      <v-card>
        <v-card-title class="d-flex justify-center">
          <v-icon class="mr-2">mdi-link-variant</v-icon>
          Create Access Link
        </v-card-title>
        <v-divider></v-divider>
        <v-card-text>
          <p>Generate a link that you can share with others to give them access to your dataset. You can revoke this link at any time.</p>
          <p>Once the link is created, an email notification will be sent to you containing the link.</p>
          <p>You will never be able to see the link again after this notification so store it accordingly.</p>
          <p>Please note that a notification email will be sent to all the authors of this dataset.</p>
          <v-textarea
            label="Your token name"
            class="mt-2"
            v-model="tokenName"
            rows="1"
            :rules="[rules.required(), rules.safeCharacters()]"
            required
            outlined
          ></v-textarea>
        </v-card-text>
        <v-divider></v-divider>
        <v-card-actions>
          <v-spacer></v-spacer>
          <v-btn variant="text" text @click="createTokenDialog=false">Cancel</v-btn>
          <v-btn color="primary" text @click="createToken()">Create link</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>
    
    <!-- Request New entity Dialog -->
    <v-dialog v-model="showEntityDialog" max-width="700">
      <v-card>
        <v-card-title class="d-flex justify-center">
          <v-icon class="mr-2">mdi-flask</v-icon>
          Request a new entity
        </v-card-title>
        <v-divider></v-divider>
        <v-card-text>
          <p>Send a message to the admins to request a new entity:</p>
          <v-text-field v-model="requestedEntity" label="Entity name"
            prepend-inner-icon="mdi-flask" :rules="[rules.required(), rules.safeCharacters(), rules.maxLength(100)]"
            :maxlength="100" hide-details="auto"></v-text-field>
          <captcha-widget ref="captchaWidget"  class="mt-2" v-model="altchaPayload"></captcha-widget>
        </v-card-text>
        <v-divider></v-divider>
        <v-card-actions>
          <v-spacer></v-spacer>
          <v-btn variant="text" @click="showEntityDialog=false">Cancel</v-btn>
          <v-btn color="primary" @click="submitEntityRequest">Send request</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>
</template>

<script>
import { useAuthStore } from '@/stores/authStore'
import { useSnackbarStore } from '@/stores/snackbar'
import { useInstitutionStore } from '@/stores/institutionStore'
import api from '@/client/api'
import { rules, ORCID_AUTH_LINK } from '@/utils/final'
import InstitutionTreeSelect from '@/components/InstitutionTreeSelect.vue'
import CaptchaWidget from '@/components/CaptchaWidget.vue'
import review from "@/assets/reviewer.png"

export default {
  components: { InstitutionTreeSelect, CaptchaWidget },
  data() {
    return {
      hasSearchedRelated: false,
      relatedPage: 1,
      relatedPageSize: 30,
      relatedTotal: 0,
      relatedSortBy: [],
      notCompleted: false,
      Rlogo: review,
      createTokenDialog: false,
      tokenName: '',
      institutionsTree: [],
      fieldsOfResearch: [],
      possibleAuthors : [],
      possibleAuthors: [],
      newSubscriptionAuthor: null,   // selected user object { id, name, subtitle, ... }
      authorSearch: '',
      loadingAuthors: false,     
      form: null,
      loading: false,
      saving: false,
      rules: rules,
      linkingOrcid: false,
      formData: {
        email: '',
        firstname: '',
        lastname: '',
        institution: '',
        orcidNumber: '',
        fieldOfResearch: [],
        mailValidation: false,
        roles: []
      },
      originalData: null,
      datasets: [],
      loadingDatasets: false,
      sortBy: [{ key: 'createdAtSort', order: 'desc' }],
      headers: [
        { title: 'Title', key: 'title', sortable: true },
        { title: 'Categories', key: 'categories', sortable: true },
        { title: 'DOI', key: 'doi', sortable: true },
        { title: 'Created Date', key: 'createdAtSort', sortable: true },
        { title: 'Access Type', key: 'accessType', sortable: true },
        { title: 'Review Status', key: 'reviewStatus', sortable: true },
        { title: 'Shared Access', key: 'shared', sortable: true },
        { title: 'Actions', value: 'actions', sortable: false, align: 'start' },
      ],
      subscriptions: [],
      headersSub: [
        { title: 'Title', key: 'title', sortable: true},
        { title: 'Type', key: 'type', sortable: true},
        { title: 'Action', value: 'action', sortable: false, align: 'start' },
      ],
      search: '',
      showAddSubscriptionDialog: false,
      newSubscriptionType: 'author',
      newSubscriptionTitle: '',
      showScientificDomainDialog: false,
      requestedScientificDomain: '',
      altchaPayload: null,
      searchDatasets: '',
      showSubscribersDialog: false,
      subscribers: [],
      showRelatedDatasetsDialog: false,
      relatedDatasets: [],
      loadingRelatedDatasets: false,
      deleteId: null,
      deleteConfirmationDialog: false,
      showAccessRequestDialog: false,
      accessRequestMessage: '',
      selectedDatasetForAccessRequest: null,
      sendingAccessRequest: false,
      manageAccessDialog: false,
      showEntityDialog: false,
      requestedEntity: '',
      accessListDisplay: {
        usersWithAccess: [],
        emailsWithAccess: [],
        tokenLink: []
      },
      displayID: null,
    }
  },

  computed: {
    filteredResults() {
      if (!this.searchDatasets) return this.flattenedResults
      const searchTerm = String(this.searchDatasets).toLowerCase()
      return this.flattenedResults.filter(dataset => {
        return (
          (String(dataset.title || '')).toLowerCase().includes(searchTerm) ||
          (String(dataset.categories || '').toLowerCase().includes(searchTerm)) ||
          (String(dataset.doi || '')).toLowerCase().includes(searchTerm)
        )
      })
    },
    formattedRoles() {
      return (this.formData.roles || [])
        .filter(role => role.toLowerCase() !== 'role_verified')
        .map(role => role.replace('ROLE_', '').toLowerCase())
    },
    isAdminApproved() {
      return (this.formData.roles || []).includes('ROLE_VERIFIED')
    },
    hasPassword() {
      return this.authStore?.user?.email && !this.authStore?.user?.areOrcidLinked
    },
    isOrcidLinked() {
      return this.authStore?.user?.areOrcidLinked || false
    },
    flattenedResults() {
      if (!Array.isArray(this.datasets)) return []
      return this.datasets.map(dataset => ({
        id: dataset.id,
        title: dataset.title || 'Untitled',
        categories: dataset.categories || [],
        doi: dataset.doi || '-',
        createdAt: dataset.createdAt,
        createdAtSort: this.getTimestamp(dataset.createdAt),
        createdAtLabel: this.formatDisplayDate(dataset.createdAt),
        accessType: dataset.accessType,
        reviewStatus: dataset.reviewed,
        shared: dataset.shared || false,
      }))
    },
    relatedDatasetsTableItems() {
      if (!Array.isArray(this.relatedDatasets)) return []
      return this.relatedDatasets.map((dataset) => ({
        ...dataset,
        createdAtSort: this.getTimestamp(dataset.createdAt),
        createdAtLabel: this.formatDisplayDate(dataset.createdAt),
      }))
    },
    filteredSubscriptions() {
      if (!this.search) return this.subscriptions
      const searchTerm = String(this.search).toLowerCase()
      return this.subscriptions.filter(sub => {
        return (
          (String(sub.title || '')).toLowerCase().includes(searchTerm) ||
          (String(sub.type || '')).toLowerCase().includes(searchTerm)
        )
      })
    }
  },
  
  created() {
    this.authStore = useAuthStore()
    this.snackbar = useSnackbarStore()
    this.institutionStore = useInstitutionStore()
    // non-reactive helpers for the debounced search
    this.authorSearchTimer = null
    this.authorSearchRequestId = 0
  },

  beforeUnmount() {
    clearTimeout(this.authorSearchTimer)
  },

  watch: {
    // reset the subscription form whenever the dialog closes (cancel, click outside, after add)
    showAddSubscriptionDialog(open) {
      if (!open) this.resetSubscriptionForm()
    },
  },

  async mounted() {
    try {
      this.institutionsTree = await this.buildTree('institutions')
    } catch (e) {
      console.error('Failed to build institutions tree', e)
    }

    await this.loadResearchFields()
    await this.loadUserData()
    this.loadUserDatasets()
    this.loadSubscriptions()
    this.handleOrcidLinkCallback()

    const orcidNumberFromAuth = sessionStorage.getItem('orcidNumberFromAuth')
    if (orcidNumberFromAuth) {
      this.formData.orcidNumber = orcidNumberFromAuth
      const isLoadedOrcidValid = this.isValidOrcid(orcidNumberFromAuth)
      sessionStorage.removeItem('orcidNumberFromAuth')
      this.snackbar.trigger({ message: 'ORCID number retrieved successfully!', color: 'success', icon: 'mdi-check' })
    }

    if (!this.authStore.user.roles.includes('ROLE_COMPLETED')){
      this.notCompleted = "Profile"
    }
  },

  methods: {
    async submitEntityRequest(){
      const EntityName = String(this.requestedEntity || '').trim()
      if (!EntityName) {
        this.snackbar.trigger({ message: 'Please enter an entity name.', color: 'warning', icon: 'mdi-alert' })
        return
      }
      if (!this.altchaPayload) {
        this.snackbar.trigger({ message: 'Please complete the captcha before sending your request.', color: 'warning', icon: 'mdi-alert' })
        return
      }

      try {
        await api.post('/api/message', {
          authorId: 'ADMIN',
          subject: 'Entity addition request',
          message: `Requested entity: ${EntityName}\nSource: DatasetForm:${this.file_workflow}`,
          userEmail: this.authStore?.user?.email || undefined,
          userId: this.authStore?.user?.email || this.authStore?.user?.id || undefined,
          altcha: this.altchaPayload,
        })
        this.showEntityDialog = false
        this.requestedEntity = ''
        this.altchaPayload = null
        this.$refs.captchaWidget?.reset?.()
        this.snackbar.trigger({ message: 'Request sent. The entity will only be added after validation.', color: 'success', icon: 'mdi-check' })
      } catch (error) {
        console.error('Failed to send entity addition request', error)
        this.snackbar.trigger({ message: 'Failed to send request. Please try again later.', color: 'error', icon: 'mdi-close' })
      }
    },
     async revokeAccess(userId) {
      //Ask the user if they want to remove this access
      if (confirm('Are you sure you want to remove access for this user?')) {
        try{
          const response = await api.post('/api/data/revokeAccess', { datasetId: this.displayID, user: userId })
          if (response.status === 200) {
            const newAccessList = await this.manageAccess(this.displayID)
            const target = this.datasets.find(d => d.id === this.displayID)
            if (target) target.accessList = newAccessList
            this.accessListDisplay = newAccessList
            this.snackbar.trigger({ message: 'Access successfully removed', color: 'success' })
          }
          else{
            this.snackbar.trigger({ message: 'Failed to remove access request', color: 'error' })
          }
        } catch (error) {
          console.error('Failed to remove access request:', error)
          this.snackbar.trigger({ message: 'An error occurred while removing access request. Please try again later.', color: 'error' })
        }
      }
    },
    async createToken(){
      if (this.tokenName.trim() === '') {
        this.snackbar.trigger({ message: 'Token name cannot be empty.', color: 'error' })
        return
      }
      await api.post(`/api/data/createAccessToken/${this.displayID}`,{
        tokenName: this.tokenName
      }).then(
        success => {
          this.snackbar.trigger({ message: 'Access link created successfully. Check your email for the link.', color: 'success' })
        }
      ).catch(
        error => {
          this.snackbar.trigger({ message: 'Failed to create access link: ' + (error?.response?.data?.message || ''), color: 'error' })
        }
      )
      this.createTokenDialog = false
      const newAccessList = await this.manageAccess(this.displayID)
      const target = this.datasets.find(d => d.id === this.displayID)
      this.accessListDisplay = newAccessList
      // update datasets shared property
      if (target) target.shared = newAccessList.usersWithAccess.length > 0 || newAccessList.emailsWithAccess.length > 0 || newAccessList.tokenLink.length > 0
    },
    async manageAccess(datasetId) {
      try {
        const response = await api.get(`/api/data/getUsersWithAccess`, { params: { datasetId: datasetId } })
        this.accessListDisplay = {
          usersWithAccess: response.data.usersWithAccess || [],
          emailsWithAccess: response.data.emailsWithAccess || [],
          tokenLink: response.data.tokenLink || []
        }
        return response.data || []
      } catch (response) {
        this.snackbar.trigger({ message: 'Failed to fetch access list: ' + (response?.data?.message || ''), color: 'error' })
      }
    },
    onAuthorSearch(value) {
      const term = String(value ?? '').trim()
      this.authorSearch = term
      clearTimeout(this.authorSearchTimer)

      // After a selection, Vuetify sets the search text to the selected item's title.
      // Don't refetch in that case.
      if (this.newSubscriptionAuthor && term === this.newSubscriptionAuthor.name) return

      // The backend needs at least 2 characters to be useful
      if (term.length < 2) {
        this.authorSearchRequestId++ // invalidate any in-flight request
        this.loadingAuthors = false
        this.possibleAuthors = this.newSubscriptionAuthor ? [this.newSubscriptionAuthor] : []
        return
      }

      this.authorSearchTimer = setTimeout(() => this.searchAuthors(term), 300)
    },
    async searchAuthors(term) {
      const requestId = ++this.authorSearchRequestId
      this.loadingAuthors = true
      try {
        const response = await api.get('/api/user/users', { params: { q: term, limit: 20 } })
        if (requestId !== this.authorSearchRequestId) return // a newer search superseded this one

        const users = Array.isArray(response.data?.users) ? response.data.users : []
        this.possibleAuthors = users.map(u => ({
          id: u.id,
          name: `${u.firstname || ''} ${u.name || ''}`.trim(),
          subtitle: [u.orcid, u.email].filter(Boolean).join(' · '),
        }))
      } catch (e) {
        if (requestId !== this.authorSearchRequestId) return
        console.error('Failed to search authors:', e)
        this.possibleAuthors = []
      } finally {
        if (requestId === this.authorSearchRequestId) this.loadingAuthors = false
      }
    },
    resetSubscriptionForm() {
      clearTimeout(this.authorSearchTimer)
      this.authorSearchRequestId++
      this.newSubscriptionType = 'author'
      this.newSubscriptionTitle = ''
      this.newSubscriptionAuthor = null
      this.possibleAuthors = []
      this.authorSearch = ''
      this.loadingAuthors = false
    },
    deleteDataset(id){
      // ask for confirmation before delete
      api.post(`/api/data/delete-draft/${id}`, { email: this.authStore.user.email })
        .then(response => {
          if (response.status === 200) {
            this.snackbar.trigger({ message: 'Dataset deleted successfully.', color: 'success', icon: 'mdi-check' })
            this.loadUserDatasets()
          } else {
            this.snackbar.trigger({ message: 'Failed to delete dataset. Please try again later.', color: 'error', icon: 'mdi-alert' })
          }
        })
        .catch(e => {
          console.error('Failed to delete dataset:', e)
          this.snackbar.trigger({ message: 'An error occurred while deleting the dataset. Please try again later.', color: 'error', icon: 'mdi-alert' })
        })
      this.deleteConfirmationDialog = false
      this.deleteId = false
    },
    getTimestamp(value) {
      if (!value) return 0
      const date = new Date(value)
      return Number.isNaN(date.getTime()) ? 0 : date.getTime()
    },
    formatDisplayDate(value) {
      const timestamp = this.getTimestamp(value)
      if (!timestamp) return '-'
      return new Date(timestamp).toLocaleDateString()
    },
    isValidOrcid(orcid) {
      if (!orcid) return false
      return /^\d{4}-\d{4}-\d{4}-\d{3}[\dX]$/.test(String(orcid))
    },
    openRequestAccessDialog(dataset) {
      this.selectedDatasetForAccessRequest = dataset
      this.accessRequestMessage = ''
      this.showAccessRequestDialog = true
    },
    closeRequestAccessDialog() {
      this.showAccessRequestDialog = false
      this.accessRequestMessage = ''
      this.selectedDatasetForAccessRequest = null
    },
    async submitAccessRequest() {
      const datasetId = this.selectedDatasetForAccessRequest?.id
      const message = String(this.accessRequestMessage || '').trim()

      if (!datasetId) {
        this.snackbar.trigger({ message: 'No dataset selected.', color: 'error', icon: 'mdi-alert' })
        return
      }

      if (!message) {
        this.snackbar.trigger({ message: 'Please enter a message for your request.', color: 'warning', icon: 'mdi-alert' })
        return
      }

      this.sendingAccessRequest = true
      try {
        const response = await api.post('/api/data/addAuthorRequest', {
          datasetId,
          userId: this.authStore.user.id,
          message,
        })

        if (response.status === 200) {
          this.snackbar.trigger({ message: 'Your request has been sent to the dataset owner.', color: 'success', icon: 'mdi-check' })
        } else {
          this.snackbar.trigger({ message: 'An error occurred while sending your request. Please try again later.', color: 'error', icon: 'mdi-alert' })
        }
        this.closeRequestAccessDialog()
      } catch (e) {
        console.error('Failed to send access request:', e)
        const serverMessage = e?.response?.data?.message || ''
        if (serverMessage.includes('No other authors')) {
          this.snackbar.trigger({ message: 'This dataset has no other authors to send a request to. Please contact the admins to get help.', color: 'warning', icon: 'mdi-alert' })
        } else {
          this.snackbar.trigger({ message: 'An error occurred while sending your request. Please try again later.', color: 'error', icon: 'mdi-alert' })
        }
      } finally {
        this.sendingAccessRequest = false
      }
    },
    showSubscribers() {
      api.get('/api/subscription/fetchSubscribers')
        .then(response => {
          if (response.status === 200 && Array.isArray(response.data.subscribers)) {
            this.subscribers = response.data.subscribers
          } else {
            this.snackbar.trigger({ message: 'Could not fetch subscribers.', color: 'error', icon: 'mdi-alert' })
            this.subscribers = []
          }
        })
        .catch(e => {
          console.error('Failed to fetch subscribers:', e)
          this.subscribers = []
        })
        
      this.showSubscribersDialog = true
    },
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
        } else {
          console.error('Failed to fetch scientific domains list')
        }
      } catch (e) {
        console.error('Failed to fetch scientific domains list', e)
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
        const requesterEmail = this.formData.email || this.authStore?.user?.email
        await api.post('/api/message', {
          authorId: 'ADMIN',
          subject: 'Scientific domain addition request',
          message: `Requested domain: ${domainName}`,
          userEmail: requesterEmail || undefined,
          userId: requesterEmail || this.authStore?.user?.id || undefined,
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
    async buildTree(list) {
      let localList = []
      let employer_num = 'all'
      if (list === 'institutions') employer_num = '1'
      else if (list === 'funders') employer_num = '0'
      else if (list === 'publishers') employer_num = 'all'

      const response = await api.get('/api/entity/list', { params: { employer: employer_num } })
      localList = response.data.list || []

      const categoriesList = await this.institutionStore.getCategories()

      const normalizeEntity = (e) => ({ id: e.id, label: e.name, category_id: e.category?.id })
      const normalized = localList.map(normalizeEntity)

      const categoryItems = categoriesList.map(cat => {
        const children = normalized.filter(e => e.category_id == cat.id).map(e => ({ id: e.id, label: e.label }))
        return { id: cat.id, label: cat.name, children }
      }).filter(cat => cat.children && cat.children.length > 0)

      const promoted = []
      const filteredCategoryItems = categoryItems.filter(cat => {
        const isNoChild = String(cat.label || '').includes('no-child')
        if (isNoChild) {
          cat.children.forEach(child => promoted.push({ id: child.id, label: child.label }))
          return false
        }
        return true
      })

      const uncategorized = normalized.filter(e => !e.category_id).map(e => ({ id: e.id, label: e.label }))
      return [...filteredCategoryItems, ...promoted, ...uncategorized]
    },
    async institutionName(institutionId) {
      try {
        return await this.institutionStore.fetchNameById(institutionId, false) || ''
      } catch (e) {
        console.error('Failed to fetch institution name', e)
        return ''
      }
    },
    async loadUserData() {
      this.loading = true
      try {
        const response = await api.get('/api/userInfo')
        const user = response.data.user || response.data
        this.authStore.setUser(user)
        const loadedOrcid = user.orcid_sub || user.orcidSub || user.orcid_num || user.orcidNumber || ''
        const isLoadedOrcidValid = this.isValidOrcid(loadedOrcid)

        this.formData = {
          email: user.email || '',
          firstname: user.firstname || '',
          lastname: user.name || '',
          institution: await this.institutionName(user.institution) || '',
          orcidNumber: loadedOrcid,
          fieldOfResearch: this.normalizeResearchFields(user.research_field || user.fieldOfResearch || []),
          mailValidation: user.mailValidation || false,
          roles: user.roles || []
        }
        this.orcidLockedFromLoad = isLoadedOrcidValid
        this.originalOrcidLockedFromLoad = isLoadedOrcidValid
        this.originalData = JSON.parse(JSON.stringify(this.formData))
      } catch (error) {
        console.error('Error loading user data:', error)
        this.snackbar.trigger({ message: 'Error loading user data', color: 'error', icon: 'mdi-close' })
      } finally {
        this.loading = false
      }
    },
    async loadUserDatasets() {
      this.loadingDatasets = true
      try {
        const userId = this.authStore.user.id
        if (!userId) { console.error('User ID not found'); this.datasets = []; return }
        const response = await api.get('/api/data/search', { params: { userId } })
        const data = response.data
        if (Array.isArray(data)) this.datasets = data
        else if (data.datasets && Array.isArray(data.datasets)) this.datasets = data.datasets
        else if (data.results && Array.isArray(data.results)) this.datasets = data.results
        else { console.warn('Unexpected response format:', data); this.datasets = [] }
      } catch (error) {
        if (error.response?.status === 404) { console.warn('No datasets found for user'); this.datasets = []; return }
        console.error('Error loading user datasets:', error)
        this.datasets = []
        this.snackbar.trigger({ message: error.response?.data?.error || 'Error loading datasets', color: 'error', icon: 'mdi-close' })
      } finally {
        this.loadingDatasets = false
      }
    },
    formatSub(subs) {
      if (!subs) return []
      // if (Array.isArray(subs)) {
      //   return subs.map(item => {
      //     if (item && typeof item === 'object') {
      //       const title = item.name 
      //       if (item.author) return { type: 'author', title, id: item.id }
      //       if (item.domain) return { type: 'domain', title, id: item.id }
      //       return { type: 'unknown', title: title || JSON.stringify(item) }
      //     }
      //     return { type: 'unknown', title: String(item) }
      //   })
      // }
      if (typeof subs === 'object') {
        const result = []
        Object.entries(subs).forEach(([key, values]) => {
          if (!Array.isArray(values)) return
          const type = key.endsWith('s') ? key.slice(0, -1) : key
          values.forEach(v => {
            if (v && typeof v === 'object') {
              const title = v.name
              result.push({ type, title, id: v.id })
            } else {
              result.push({ type, title: String(v), id: null })
            }
          })
        })
        return result
      }
      console.warn('formatSub received unsupported type:', typeof subs, subs)
      return []
    },
    async loadSubscriptions() {
      const userId = this.authStore.user.id
      if (!userId) { console.error('User ID not found'); this.datasets = []; return }
      try {
        const response = await api.get('/api/subscription/fetchSubscriptions')
        if (response.status === 200) this.subscriptions = this.formatSub(response.data.subscriptions)
        else { this.snackbar.trigger({ message: 'Unexpected response format:', color: 'error' }); this.subscriptions = [] }
      } catch (e) {
        console.error('Error loading subscriptions:', e)
        this.subscriptions = []
        this.snackbar.trigger({ message: 'Error loading subscriptions', color: 'error' })
      }
    },
    goToDetail(doi) { this.$router.push({ path: `/data/show/${doi}` }) },
    openDatasetInNewTab(doi) { window.open(this.$router.resolve({ path: `/data/show/${doi}` }).href, '_blank') },
    goToAuthor(id) { this.$router.push({ name: 'AuthorPage', params: { id } }) },
    categorySearch(query) {
      this.$router.push({ name: "CategoryResults", params: { category: query }, query: { q: "" } })
    },
    goToModifyDataset(id) { this.$router.push({ name: 'ModifyDataset', params: { id } }) },
    async findMoreDataset() {
      this.relatedPage = 1
      this.relatedSortBy = []
      this.relatedDatasets = []
      this.relatedTotal = 0
      this.hasSearchedRelated = false
      this.showRelatedDatasetsDialog = true
    },
    async fetchRelatedDatasets(options = {}) {
      if (this.loadingRelatedDatasets) return   // reentrancy guard, keep this regardless
      this.loadingRelatedDatasets = true
      const sort = options.sortBy?.[0] ?? this.relatedSortBy?.[0]
      const sortKeyMap = { title: 'title', createdAtSort: 'date' }

      try {
        const response = await api.get('/api/data/findRelatedToUser', {
          params: {
            page: options.page ?? this.relatedPage,
            pageSize: options.itemsPerPage ?? this.relatedPageSize,
            sortField: sortKeyMap[sort?.key] ?? 'relevance',
            sortAsc: sort ? sort.order !== 'desc' : true,
          },
        })
        this.relatedDatasets = Array.isArray(response.data.datasets) ? response.data.datasets : []
        this.relatedTotal = response.data.total ?? 0
      } catch (e) {
        console.error('Failed to fetch related datasets:', e)
        this.snackbar.trigger({ message: 'Failed to fetch related datasets.', color: 'error', icon: 'mdi-alert' })
        this.relatedDatasets = []
        this.relatedTotal = 0
      } finally {
        this.loadingRelatedDatasets = false
        this.hasSearchedRelated = true
      }
    },
    async saveChanges() {
      const validation = await this.$refs.form.validate()
      const valid = validation?.valid ?? validation === true
      if (!valid) {
        this.snackbar.trigger({ message: 'Please fix the errors in the form', color: 'warning', icon: 'mdi-alert' })
        return
      }

      const normalizedResearchFields = this.normalizeResearchFields(this.formData.fieldOfResearch)

      if (
        this.formData.firstname === this.originalData.firstname &&
        this.formData.lastname === this.originalData.lastname &&
        this.formData.institution === this.originalData.institution &&
        this.formData.orcidNumber === this.originalData.orcidNumber &&
        JSON.stringify(normalizedResearchFields) === JSON.stringify(this.originalData.fieldOfResearch)
      ) {
        this.snackbar.trigger({ message: 'No changes to save', color: 'primary', icon: 'mdi-information' })
        return
      }

      this.saving = true
      const hasOrcidChanged = this.formData.orcidNumber !== this.originalData.orcidNumber
      try {
        const response = await api.patch('/api/updateUserInfo', {
          firstname: this.formData.firstname,
          name: this.formData.lastname,
          institution: this.formData.institution,
          orcidSub: this.formData.orcidNumber,
          research_field: normalizedResearchFields,
        })

        if (response.data.user) this.authStore.setUser(response.data.user)
        else this.authStore.setUser({ ...this.authStore.user, firstname: this.formData.firstname, name: this.formData.lastname, institution: this.formData.institution, orcidSub: this.formData.orcidNumber, research_field: normalizedResearchFields, fieldOfResearch: normalizedResearchFields })

        this.formData.fieldOfResearch = normalizedResearchFields
        this.originalData = JSON.parse(JSON.stringify(this.formData))
        this.snackbar.trigger({ message: 'Profile updated successfully!', color: 'success', icon: 'mdi-check' })
      } catch (error) {
        console.error('Error updating profile:', error)
        this.snackbar.trigger({ message: error.response?.data?.error || 'Failed to update profile', color: 'error', icon: 'mdi-close' })
      } finally {
        this.saving = false
      }
    },
    resetForm() {
      this.formData = JSON.parse(JSON.stringify(this.originalData))
      this.snackbar.trigger({ message: 'Form reset to original values', color: 'primary', icon: 'mdi-information' })
    },
    getOrcidNumber() {
      sessionStorage.setItem('orcidMode', 'getNumber')
      sessionStorage.setItem('returnToProfile', 'true')
      window.location.href = ORCID_AUTH_LINK
    },
    linkOrcidAccount() {
      sessionStorage.setItem('redirectAfterOrcidLink', '/profile')
      sessionStorage.setItem('orcidLinkMode', 'link')
      window.location.href = ORCID_AUTH_LINK
    },
    async unlinkOrcidAccount() {
      if (!confirm('Are you sure you want to unlink your ORCID account? You will need to use email and password to log in.')) return
      this.linkingOrcid = true
      try {
        const response = await api.patch('/api/orcid/unlink')
        this.authStore.setUser({ ...this.authStore.user, areOrcidLinked: false })
        this.loadUserData()
        this.snackbar.trigger({ message: response.data.message || 'ORCID account unlinked successfully!', color: 'success', icon: 'mdi-check' })
      } catch (error) {
        console.error('Error unlinking ORCID account:', error)
        this.snackbar.trigger({ message: error.response?.data?.error || 'Failed to unlink ORCID account', color: 'error', icon: 'mdi-close' })
      } finally {
        this.linkingOrcid = false
      }
    },
    async handleOrcidLinkCallback() {
      const code = this.$route.query.code
      const linkMode = sessionStorage.getItem('orcidLinkMode')
      if (code && linkMode === 'link') {
        this.linkingOrcid = true
        sessionStorage.removeItem('orcidLinkMode')
        sessionStorage.removeItem('redirectAfterOrcidLink')
        try {
          const response = await api.patch(`/api/orcid/link/${code}`)
          this.authStore.setUser({ ...this.authStore.user, areOrcidLinked: true })
          this.loadUserData()
          this.snackbar.trigger({ message: response.data.message || 'ORCID account linked successfully!', color: 'success', icon: 'mdi-check' })
          this.$router.replace({ query: {} })
        } catch (error) {
          console.error('Error linking ORCID account:', error)
          this.snackbar.trigger({ message: error.response?.data?.error || 'Failed to link ORCID account', color: 'error', icon: 'mdi-close' })
        } finally {
          this.linkingOrcid = false
        }
      }
    },
    async unsubscribe(item) {
      try {
        if (item.type === 'author') {
            await api.delete('/api/subscription/unsubscribe/author', { data: { authorId: item.id, userId: this.authStore.user.id } })
        }
        else if (item.type === 'domain') {
            await api.delete('/api/subscription/unsubscribe/category', { data: { CategoryId: item.id, userId: this.authStore.user.id } })
        }
        await this.loadSubscriptions()       // refreshes this page's local list for display
        await this.authStore.refreshUserFromApi() // refreshes the store, correct shape guaranteed
        this.snackbar.trigger({ message: 'Unsubscribed', color: 'success', icon: 'mdi-check' })
      } catch (e) {
        console.error('Failed to unsubscribe:', e)
        this.snackbar.trigger({ message: 'Failed to unsubscribe', color: 'error', icon: 'mdi-close' })
      }
    },
    async addSubscription() {
      const isAuthor = this.newSubscriptionType === 'author'
      const missing = isAuthor ? !this.newSubscriptionAuthor?.id : !this.newSubscriptionTitle
      if (!this.newSubscriptionType || missing) {
        this.snackbar.trigger({ message: 'Please fill subscription fields', color: 'warning' })
        return
      }
      try {
        if (isAuthor) {
          await api.post('/api/subscription/subscribe/author', {
            authorId: this.newSubscriptionAuthor.id,
            userId: this.authStore.user.id,
          })
        } else if (this.newSubscriptionType === 'domain') {
          await api.post('/api/subscription/subscribe/category', {
            domain: this.newSubscriptionTitle,
            userId: this.authStore.user.id,
          })
        }
        this.showAddSubscriptionDialog = false
        await this.loadSubscriptions()
        await this.authStore.refreshUserFromApi()
        this.snackbar.trigger({ message: 'Subscription added', color: 'success', icon: 'mdi-check' })
      } catch (e) {
        console.error('Failed to add subscription:', e)
        this.snackbar.trigger({ message: 'Failed to add subscription', color: 'error', icon: 'mdi-close' })
      }
    }
  }
}
</script>

<style scoped>
:deep(.v-field) {
  opacity: 1;
}

:deep(.v-field--disabled) {
  opacity: 1;
}
</style>
