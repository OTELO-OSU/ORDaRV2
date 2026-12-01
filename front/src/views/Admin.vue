<template>
  <v-container fluid class="py-8">
    <v-card-title class="text-h4 text-center">
      <v-icon class="me-2">mdi-shield-crown-outline</v-icon>
      <b>Administration</b>
    </v-card-title>
    <v-card-subtitle class="text-center mb-4">
      {{ this.authStore.user.roles.includes('ROLE_ADMIN') ? 'User and scientific domain Management' : 'User Management' }}
    </v-card-subtitle>

    <div  v-if="this.authStore.user.roles.includes('ROLE_ADMIN')"> 
      <v-tabs v-model="tab" class="mt-2" bg-color="tab" color="blue-darken-4" grow align-tabs="center" show-arrows>
        <v-tab value="user">Users</v-tab>
        <v-tab value="domain">Scientific domains</v-tab>
        <v-tab value="ror"  @click="fetchRORUpdate()">Entities</v-tab>
      </v-tabs>

      <v-tabs-window v-model="tab" class="mt-4">
        <v-tabs-window-item value="user">
          <v-card>
            <v-card-title class="text-center">
              <v-icon class="mr-2" color="orange-darken-4">mdi-account-edit</v-icon>
              Users
            </v-card-title>
            <v-card-subtitle class="text-center">
              Manage user accounts and their permissions
            </v-card-subtitle>
            <v-card-text>
              <v-card-text class="text-left mb-4">
                <u class="underlined">Description of the roles :</u>
                <ul class="text-left mt-1">
                  <li><b>Admin</b> : can manage all users, including other admins. Can approve users, change roles, and delete accounts.</li>
                  <li><b>Scientific Officer</b> : can manage users that are assigned to them (based on the fields of research). Can approve users, change roles, and delete accounts for their assigned users.</li>
                  <li><b>Reviewer</b> : can review datasets but has no user management privileges.</li>
                  <li><b>User</b> : regular users with no administrative privileges.</li>
                  <li><b>Completed</b> : users who have completed their profile information.</li>
                </ul>
              </v-card-text>
              <v-divider class="my-4"></v-divider>

              <v-row>
                <v-col>
                  <v-text-field
                    v-model="search"
                    label="Search users"
                    prepend-inner-icon="mdi-magnify"
                    clearable
                  ></v-text-field>
                </v-col>
              </v-row>

              <v-row v-if="loading" class="justify-center">
                <v-col cols="auto">
                  <v-progress-circular indeterminate></v-progress-circular>
                </v-col>
              </v-row> 

              <v-row v-else>
                <v-col>
                  <v-card-title class="mt-6 mb-2 text-h6">
                    <v-icon class="mr-2">mdi-account-alert-outline</v-icon>
                    <b>Pending Users</b>
                  </v-card-title>
                  <v-data-table
                    :headers="headers"
                    :items="filteredPendingUsers"
                    v-model:sort-by="sortByUser"
                    :loading="loading"
                    class="elevation-1"
                    @click:row="openAuthorPage"
                    v-if="filteredPendingUsers.length!==0"
                  >
                    <template v-slot:item.roles_pretty="{ item }">
                      <div class="roles-container">
                        <v-chip
                          v-for="role in prettyRoles(item.roles)"
                          :key="role"
                          :color="role.toLowerCase().includes('admin') ? 'error' : 'primary'"
                          text-color="white"
                          class="mr-1"
                        >
                          {{ role==='restricted_admin' ? 'scientific officer' : role==='researcher' ? 'user' : role }}
                        </v-chip>
                      <p v-if="item.roles.length === 0 || ( item.roles.length === 1 && item.roles.includes('ROLE_VERIFIED') )" class="mt-1 mb-0 text-caption text-red">
                        <i>No roles assigned</i>
                      </p>
                      </div>
                    </template>

                    <template v-slot:item.admin="{ item }">
                      <v-chip
                        :color="item.admin ? 'error' : 'primary'"
                        text-color="white"
                      >
                        {{ item.admin ? 'Admin' : 'User' }}
                      </v-chip>
                    </template>

                    <template v-slot:item.mailValidation="{ item }">
                      <v-icon :color="item.mailValidation ? 'success' : 'error'">
                        {{ item.mailValidation ? 'mdi-check-circle' : 'mdi-close-circle' }}
                      </v-icon>
                    </template>

                    <template v-slot:item.masterValidation="{ item }">
                      <v-icon :color="item.roles.includes('ROLE_VERIFIED') ? 'success' : 'error'">
                        {{ item.roles.includes('ROLE_VERIFIED') ? 'mdi-check-circle' : 'mdi-close-circle' }}
                      </v-icon>
                    </template>

                    <template v-slot:item.actions="{ item }">
                      <v-btn
                        v-if="!item.roles.includes('ROLE_VERIFIED')"
                        small
                        color="success"
                        variant="outlined"
                        class="mr-2 mb-1"
                        @click.stop="approveUser(item.email)"
                      >
                        <v-icon size="small" class="mr-1">mdi-check-circle</v-icon>
                        Approve
                      </v-btn>
                      <v-btn
                        small
                        color="primary"
                        variant="outlined"
                        class="mr-2"
                        @click.stop="openRoleDialog(item)"
                      >
                        <v-icon size="small" class="mr-1">mdi-briefcase-edit-outline</v-icon>
                        Give Role
                      </v-btn>
                      <v-btn
                        small
                        color="error"
                        variant="outlined"
                        @click.stop="deleteUser(item.email)"
                      >
                        <v-icon size="small" class="mr-1">mdi-trash-can-outline</v-icon>
                      </v-btn>
                    </template>
                  </v-data-table>
                  <div v-else class="font-italic">No pending users available</div>

                  <v-divider v-if="!loading && filteredCompletedUsers.length !== 0" variant="dotted" class="my-4"></v-divider>

                  <v-card-title class="mt-6 mb-2 text-h6">
                    <v-icon class="mr-2">mdi-account-check-outline</v-icon>
                    <b>Completed Users</b>
                  </v-card-title>
                  <v-data-table
                  :headers="headers"
                  :items="filteredCompletedUsers"
                  v-model:sort-by="sortByUser"
                  :loading="loading"
                  class="elevation-1"
                  @click:row="openAuthorPage"
                  >
                  <template v-slot:item.roles_pretty="{ item }">
                    <div class="roles-container">
                      <v-chip
                        v-for="role in prettyRoles(item.roles)"
                        :key="role"
                        :color="role.toLowerCase().includes('admin') ? 'error' : 'primary'"
                        text-color="white"
                        class="mr-1"
                      >
                        {{ role==='restricted_admin' ? 'scientific officer' : role==='researcher' ? 'user' : role }}
                      </v-chip>
                    </div>
                  </template>

                  <template v-slot:item.admin="{ item }">
                    <v-chip
                      :color="item.admin ? 'error' : 'primary'"
                      text-color="white"
                    >
                      {{ item.admin ? 'Admin' : 'User' }}
                    </v-chip>
                  </template>

                  <template v-slot:item.mailValidation="{ item }">
                    <v-icon :color="item.mailValidation ? 'success' : 'error'">
                      {{ item.mailValidation ? 'mdi-check-circle' : 'mdi-close-circle' }}
                    </v-icon>
                  </template>

                  <template v-slot:item.masterValidation="{ item }">
                    <v-icon :color="item.roles.includes('ROLE_VERIFIED') ? 'success' : 'error'">
                      {{ item.roles.includes('ROLE_VERIFIED') ? 'mdi-check-circle' : 'mdi-close-circle' }}
                    </v-icon>
                  </template>

                  <template v-slot:item.actions="{ item }">
                    <v-btn
                      v-if="!item.roles.includes('ROLE_VERIFIED')"
                      small
                      color="success"
                      variant="outlined"
                      class="mr-2 mb-1"
                      @click.stop="approveUser(item.email)"
                    >
                      <v-icon size="small" class="mr-1">mdi-check-circle</v-icon>
                      Approve
                    </v-btn>
                    <v-btn
                      small
                      color="primary"
                      variant="outlined"
                      class="mr-2"
                      @click.stop="openRoleDialog(item)"
                    >
                      <v-icon size="small" class="mr-1">mdi-briefcase-edit-outline</v-icon>
                      Change Role
                    </v-btn>
                    <v-btn
                      small
                      color="error"
                      variant="outlined"
                      @click.stop="deleteUser(item.email)"
                    >
                      <v-icon size="small" class="mr-1">mdi-trash-can-outline</v-icon>
                    </v-btn>
                  </template>
                </v-data-table>
                </v-col>
              </v-row>
            </v-card-text>
          </v-card>
        </v-tabs-window-item>
        <v-tabs-window-item value="domain">
          <v-card>
          <v-card-title class="text-h5 text-center">
            <v-icon class="mr-2" color="orange-darken-4">mdi-flask-plus-outline</v-icon>
            Scientific domains
          </v-card-title>
          <v-card-subtitle class="text-center">
            Add and edit scientific domains
          </v-card-subtitle>
          <v-card-text class="text-left mb-4">
            <v-row class="mt-2">
              <v-col>
                <v-text-field
                  v-model="searchScientificDomains"
                  label="Search scientific domains"
                  prepend-inner-icon="mdi-magnify"
                  clearable
                ></v-text-field>
              </v-col>
            </v-row>

            <v-col>
              <v-data-table
                :headers="scientificDomainsHeaders"
                :items="filteredScientificDomains"
                v-model:sort-by="sortBy"
                :loading="loading"
                class="elevation-1"
              >
                <template v-slot:item.action="{ item }">
                  <v-btn
                    small
                    color="error"
                    variant="outlined"
                    @click="openEditDomainDialog(item)"
                  >
                    <v-icon size="small" class="mr-1">mdi-pencil-outline</v-icon>
                  </v-btn>
                </template>
              </v-data-table>
            </v-col>
          </v-card-text>
          <v-card-actions>
            <v-btn color="primary" class="mt-4" prepend-icon="mdi-plus" @click="showAddDomainDialog = true">
              Add Scientific Domain
            </v-btn>
          </v-card-actions>
        </v-card>
        </v-tabs-window-item>
        <v-tabs-window-item value="ror">
        <v-card v-if="!loadROR && RORUpdateList.length > 0">
          <v-card-title class="text-h5 text-center">
            <v-icon class="mr-2" color="orange-darken-4">mdi-identifier</v-icon>
            ROR update
          </v-card-title>
          <v-card-subtitle class="text-center">
            Manage ROR possible updates
          </v-card-subtitle>
          <v-card-text class="text-left mb-4">
            <v-col>
              <v-data-table
                :headers="RORHeader"
                :items="RORUpdateList"
                :loading="loading"
                class="elevation-1"
              >
              <template v-slot:item.rORId="{ item }">
                <a v-if="item.rORId" :href="`${item.rORId}`" target="_blank">{{ item.rORId }}</a>
                <p v-else>-</p>
              </template>
              <template v-slot:item.suggestionRORId="{ item }">
                <a :href="`${item.suggestionRORId}`" target="_blank">{{ item.suggestionRORId }}</a>
              </template>
                <template v-slot:item.action="{ item }">
                  <v-btn
                    small
                    color="success"
                    variant="outlined"
                    @click="showAcceptRORDialog = true; selectedRORUpdate = item;"
                  >
                    <v-icon size="small" class="mr-1">mdi-check</v-icon>
                  </v-btn>
                   <v-btn
                    small
                    color="error"
                    variant="outlined"
                    @click="showDeleteRORDialog = true; selectedRORUpdate = item;"
                  >
                    <v-icon size="small" class="mr-1">mdi-close</v-icon>
                  </v-btn>
                </template>
              </v-data-table>
            </v-col>
          </v-card-text>
          <v-card-actions>
            <v-btn color="primary" class="mt-4" prepend-icon="mdi-magnify" @click="startUpdateSearch()">
              Search for new possible update
            </v-btn>
          </v-card-actions>
        </v-card>
        <v-card v-else-if="loadROR">
          <v-card-title class="text-h5 text-center">
            <v-icon class="mr-2" color="orange-darken-4">mdi-identifier</v-icon>
            <v-card-title>ROR update</v-card-title>
            <v-card-subtitle class="text-center">
              Searching for new possible updates...
            </v-card-subtitle>
          </v-card-title>
          <v-card-text class="text-left mb-4">
            <v-row class="justify-center">
              <v-col cols="auto">
                <v-progress-circular indeterminate></v-progress-circular>
              </v-col>
            </v-row>
          </v-card-text>
        </v-card>
        <v-card v-else>
          <v-card-title class="text-h5 text-center">
            <v-icon class="mr-2" color="orange-darken-4">mdi-identifier</v-icon>
            <v-card-title>ROR update</v-card-title>
            <v-card-subtitle class="text-center">
              Manage ROR possible updates
            </v-card-subtitle>
          </v-card-title>
          <v-card-text class="text-center mb-4">
            <p class="font-italic">No ROR updates available</p>
          </v-card-text>
          <v-card-actions>
            <v-btn color="primary" class="mt-4" prepend-icon="mdi-magnify" @click="startUpdateSearch()">
              Search for new possible update
            </v-btn>
          </v-card-actions>
        </v-card>
        <v-card>
          <v-card-text class="text-left mb-4">
            <v-row class="mt-2">
              <v-col>
                <v-text-field
                  v-model="searchEntity"
                  label="Search entities"
                  prepend-inner-icon="mdi-magnify"
                  clearable
                ></v-text-field>
              </v-col>
            </v-row>

            <v-col>
              <v-data-table
                :headers="entityHeaders"
                :items="filteredEntity"
                v-model:sort-by="sortBy"
                :loading="loading"
                class="elevation-1"
              >
                <template v-slot:item.employer="{ item }">
                  <v-chip
                    :color="item.employer ? 'success' : 'error'"
                    text-color="white"
                  >
                    {{ item.employer ? 'Yes' : 'No' }}
                  </v-chip>
                </template>
                <template v-slot:item.category="{ item }">
                  <span>{{ item.category.name !== 'no-child' ? item.category.name : '' }}</span>
                </template>
                <template v-slot:item.action="{ item }">
                  <v-btn
                    small
                    color="error"
                    variant="outlined"
                    @click="openEditEntityDialog(item)"
                  >
                    <v-icon size="small" class="mr-1">mdi-pencil-outline</v-icon>
                  </v-btn>
                </template>
              </v-data-table>
            </v-col>
          </v-card-text>
          <v-card-actions>
            <v-btn color="primary" class="mt-4" prepend-icon="mdi-plus" @click="openAddEntityDialog()">
              Add entity
            </v-btn>
          </v-card-actions>
        </v-card>
        </v-tabs-window-item>
      </v-tabs-window>
    </div>


    <v-card v-else-if="this.authStore.user.roles.includes('ROLE_RESTRICTED_ADMIN')" variant="plain">
      <v-card-text>
        <v-card-text class="text-left mb-4">
          <u class="underlined">Description of the roles :</u>
          <ul class="text-left mt-1">
            <li><b>Admin</b> : can manage all users, including other admins. Can approve users, change roles, and delete accounts.</li>
            <li><b>Scientific Officer</b> : can manage users that are assigned to them (based on the fields of research). Can approve users, change roles, and delete accounts for their assigned users.</li>
            <li><b>Reviewer</b> : can review datasets but has no user management privileges.</li>
            <li><b>User</b> : regular users with no administrative privileges.</li>
            <li><b>Completed</b> : users who have completed their profile information.</li>
          </ul>
        </v-card-text>
        <v-divider class="my-4"></v-divider>

        <v-row>
          <v-col>
            <v-text-field
              v-model="search"
              label="Search users"
              prepend-inner-icon="mdi-magnify"
              clearable
            ></v-text-field>
          </v-col>
        </v-row>

        <v-row v-if="loading" class="justify-center">
          <v-col cols="auto">
            <v-progress-circular indeterminate></v-progress-circular>
          </v-col>
        </v-row> 

        <v-row v-else>
          <v-col>
            <v-card-title class="mt-6 mb-2 text-h6">
              <v-icon class="mr-2">mdi-account-alert-outline</v-icon>
              <b>Pending Users</b>
            </v-card-title>
            <v-data-table
              :headers="headers"
              :items="filteredPendingUsers"
              v-model:sort-by="sortByUser"
              :loading="loading"
              class="elevation-1"
              @click:row="openAuthorPage"
              v-if="filteredPendingUsers.length!==0"
            >
              <template v-slot:item.roles_pretty="{ item }">
                <div class="roles-container">
                  <v-chip
                    v-for="role in prettyRoles(item.roles)"
                    :key="role"
                    :color="role.toLowerCase().includes('admin') ? 'error' : 'primary'"
                    text-color="white"
                    class="mr-1"
                  >
                    {{ role==='restricted_admin' ? 'scientific officer' : role==='researcher' ? 'user' : role }}
                  </v-chip>
                  <p v-if="item.roles.length === 0 || ( item.roles.length === 1 && item.roles.includes('ROLE_VERIFIED') )" class="mt-1 mb-0 text-caption text-red">
                    <i>No roles assigned</i>
                  </p>
                </div>
              </template>

              <template v-slot:item.admin="{ item }">
                <v-chip
                  :color="item.admin ? 'error' : 'primary'"
                  text-color="white"
                >
                  {{ item.admin ? 'Admin' : 'User' }}
                </v-chip>
              </template>

              <template v-slot:item.mailValidation="{ item }">
                <v-icon :color="item.mailValidation ? 'success' : 'error'">
                  {{ item.mailValidation ? 'mdi-check-circle' : 'mdi-close-circle' }}
                </v-icon>
              </template>

              <template v-slot:item.masterValidation="{ item }">
                <v-icon :color="item.roles.includes('ROLE_VERIFIED') ? 'success' : 'error'">
                  {{ item.roles.includes('ROLE_VERIFIED') ? 'mdi-check-circle' : 'mdi-close-circle' }}
                </v-icon>
              </template>

              <template v-slot:item.actions="{ item }">
                <v-btn
                  v-if="!item.roles.includes('ROLE_VERIFIED')"
                  small
                  color="success"
                  variant="outlined"
                  class="mr-2 mb-1"
                  @click.stop="approveUser(item.email)"
                >
                  <v-icon size="small" class="mr-1">mdi-check-circle</v-icon>
                  Approve
                </v-btn>
                <v-btn
                  small
                  color="primary"
                  variant="outlined"
                  class="mr-2"
                  @click.stop="openRoleDialog(item)"
                >
                  <v-icon size="small" class="mr-1">mdi-briefcase-edit-outline</v-icon>
                  Give Role
                </v-btn>
                <v-btn
                  small
                  color="error"
                  variant="outlined"
                  @click.stop="deleteUser(item.email)"
                >
                  <v-icon size="small" class="mr-1">mdi-trash-can-outline</v-icon>
                </v-btn>
              </template>
            </v-data-table>
            <div v-else class="font-italic">No pending users available</div>
            
            <v-divider v-if="!loading && filteredCompletedUsers.length !== 0" variant="dotted" class="my-4"></v-divider>

            <v-card-title class="mt-6 mb-2 text-h6">
              <v-icon class="mr-2">mdi-account-check-outline</v-icon>
              <b>Completed Users</b>
            </v-card-title>
            <v-data-table
              :headers="headers"
              :items="filteredCompletedUsers"
              v-model:sort-by="sortByUser"
              :loading="loading"
              class="elevation-1"
              @click:row="openAuthorPage"
            >
              <template v-slot:item.roles_pretty="{ item }">
                <div class="roles-container">
                  <v-chip
                    v-for="role in prettyRoles(item.roles)"
                    :key="role"
                    :color="role.toLowerCase().includes('admin') ? 'error' : 'primary'"
                    text-color="white"
                    class="mr-1"
                  >
                    {{ role==='restricted_admin' ? 'scientific officer' : role==='researcher' ? 'user' : role }}
                  </v-chip>
                </div>
              </template>

              <template v-slot:item.admin="{ item }">
                <v-chip
                  :color="item.admin ? 'error' : 'primary'"
                  text-color="white"
                >
                  {{ item.admin ? 'Admin' : 'User' }}
                </v-chip>
              </template>

              <template v-slot:item.mailValidation="{ item }">
                <v-icon :color="item.mailValidation ? 'success' : 'error'">
                  {{ item.mailValidation ? 'mdi-check-circle' : 'mdi-close-circle' }}
                </v-icon>
              </template>

              <template v-slot:item.masterValidation="{ item }">
                <v-icon :color="item.roles.includes('ROLE_VERIFIED') ? 'success' : 'error'">
                  {{ item.roles.includes('ROLE_VERIFIED') ? 'mdi-check-circle' : 'mdi-close-circle' }}
                </v-icon>
              </template>

              <template v-slot:item.actions="{ item }">
                <v-btn
                  v-if="!item.roles.includes('ROLE_VERIFIED')"
                  small
                  color="success"
                  variant="outlined"
                  class="mr-2 mb-1"
                  @click.stop="approveUser(item.email)"
                >
                  <v-icon size="small" class="mr-1">mdi-check-circle</v-icon>
                  Approve
                </v-btn>
                <v-btn
                  small
                  color="primary"
                  variant="outlined"
                  class="mr-2"
                  @click.stop="openRoleDialog(item)"
                >
                  <v-icon size="small" class="mr-1">mdi-briefcase-edit-outline</v-icon>
                  Change Role
                </v-btn>
                <v-btn
                  small
                  color="error"
                  variant="outlined"
                  @click.stop="deleteUser(item.email)"
                >
                  <v-icon size="small" class="mr-1">mdi-trash-can-outline</v-icon>
                </v-btn>
              </template>
            </v-data-table>
          </v-col>
        </v-row>
      </v-card-text>
    </v-card>
  </v-container>

  <!-- Role Change Dialog -->
  <v-dialog v-model="roleDialog" max-width="400px">
    <v-card>
      <v-card-title class="d-flex justify-center">
        <v-icon class="mr-2">mdi-briefcase-edit-outline</v-icon>
        Change role for {{ selectedUser?.firstname }} {{ selectedUser?.name }}
      </v-card-title>
      <v-divider></v-divider>
      <v-card-text>
        <v-container>
          <v-row>
            <v-col>
              <div v-for="role in availableRoles" :key="role">
                <v-list-item
                  @click="selectedRole = role"
                  :class="selectedRole === role ? 'selected-role' : ''"
                >
                  <template #title>
                    <span :class="role.toLowerCase().includes('admin') ? 'admin-role' : ''">
                      {{role==='restricted admin' ? 'scientific officer' : role==='researcher' ? 'user' : role }}
                    </span>
                  </template>
                </v-list-item>
              </div>
            </v-col>
          </v-row>
        </v-container>
      </v-card-text>
      <v-divider></v-divider>
      <v-card-actions>
        <v-spacer></v-spacer>
        <v-btn variant="text" @click="roleDialog = false">
          Cancel
        </v-btn>
        <v-btn color="primary" @click="updateUserRole">
          Save
        </v-btn>
      </v-card-actions>
    </v-card>
  </v-dialog>

  <!-- Add Scientific Domain Dialog -->
  <v-dialog v-model="showAddDomainDialog" max-width="400px">
    <v-card>
      <v-card-title class="d-flex justify-center">
        <v-icon class="mr-2">mdi-flask-plus-outline</v-icon>
        Add a new scientific domain
      </v-card-title>
      <v-divider></v-divider>
      <v-card-text>
        <v-text-field
          v-model="newDomainName"
          label="Scientific Domain Name"
          hide-details="auto"
        ></v-text-field>
      </v-card-text>
      <v-divider></v-divider>
      <v-card-actions>
        <v-spacer></v-spacer>
        <v-btn variant="text" @click="showAddDomainDialog = false">
          Cancel
        </v-btn>
        <v-btn color="primary" @click="addScientificDomain">
          Add
        </v-btn>
      </v-card-actions>
    </v-card>
  </v-dialog>

  <!-- Edit Scientific Domain Dialog -->
  <v-dialog v-model="showEditDomainDialog" max-width="400px">
    <v-card>
      <v-card-title class="d-flex justify-center">
        <v-icon class="mr-2">mdi-pencil-outline</v-icon>
        Edit scientific domain
      </v-card-title>
      <v-divider></v-divider>
      <v-card-text>
        <v-text-field
          v-model="newDomainName"
          label="Scientific Domain Name"
          hide-details="auto"
        ></v-text-field>
      </v-card-text>
      <v-divider></v-divider>
      <v-card-actions>
        <v-spacer></v-spacer>
        <v-btn variant="text" @click="showEditDomainDialog = false">
          Cancel
        </v-btn>
        <v-btn color="primary" @click="editScientificDomain()">
          Save
        </v-btn>
      </v-card-actions>
    </v-card>
  </v-dialog>

  <!-- Add Entity Dialog -->
  <v-dialog v-model="showAddEntityDialog" max-width="400px">
    <v-card>
      <v-card-title class="d-flex justify-center">
        <v-icon class="mr-2">mdi-flask-plus-outline</v-icon>
        Add a new entity
      </v-card-title>
      <v-divider></v-divider>
      <v-card-text>
        <v-text-field
          v-model="newEntityName"
          label="Entity french Name"
          hide-details="auto"
          class="mb-2"
        ></v-text-field>
        <v-text-field
          v-model="newEntityEnName"
          label="Entity english Name"
          hide-details="auto"
          class="mb-2"
        ></v-text-field>
        <v-text-field
          v-model="newEntityAcronym"
          label="Entity acronym (optional)"
          hide-details="auto"
          class="mb-2"
        ></v-text-field>
        <v-select
          v-model="newEntityCategory"
          :items="entityCategories"
          item-title="name"
          item-value="id"
          label="Entity Category"
          hide-details="auto"
          class="mb-2"
          clearable
        ></v-select>
         <v-text-field
          v-model="newEntityRORId"
          label="Entity ROR ID (optional)"
          hide-details="auto"
          class="mb-2"
        ></v-text-field>
        <v-checkbox
          v-model="newEntityEmployerStat"
          label="Can a user be affiliated with this entity?"
          hide-details="auto"
        ></v-checkbox>
      </v-card-text>
      <v-divider></v-divider>
      <v-card-actions>
        <v-spacer></v-spacer>
        <v-btn variant="text" @click="showAddEntityDialog = false">
          Cancel
        </v-btn>
        <v-btn color="primary" @click="addEntity">
          Add
        </v-btn>
      </v-card-actions>
    </v-card>
  </v-dialog>

  <!-- Edit Entity Dialog -->
  <v-dialog v-model="showEditEntityDialog" max-width="400px">
    <v-card>
      <v-card-title class="d-flex justify-center">
        <v-icon class="mr-2">mdi-pencil-outline</v-icon>
        Edit entity
      </v-card-title>
      <v-divider></v-divider>
      <v-card-text>
        <v-text-field
          v-model="newEntityName"
          label="Entity Name"
          hide-details="auto"
          class="mb-2"
        ></v-text-field>
        <v-text-field
          v-model="newEntityEnName"
          label="Entity english Name"
          hide-details="auto"
          class="mb-2"
        ></v-text-field>
        <v-text-field
          v-model="newEntityAcronym"
          label="Entity acronym (optional)"
          hide-details="auto"
          class="mb-2"
        ></v-text-field>
        <v-select
          v-model="newEntityCategory"
          :items="entityCategories"
          item-title="name"
          item-value="id"
          label="Entity Category"
          hide-details="auto"
          class="mb-2"
          clearable
        ></v-select>
         <v-text-field
          v-model="newEntityRORId"
          label="Entity ROR ID (optional)"
          hide-details="auto"
          class="mb-2"
        ></v-text-field>
        <v-checkbox
          v-model="newEntityEmployerStat"
          label="Can a user be affiliated with this entity?"
          hide-details="auto"
        ></v-checkbox>
      </v-card-text>
      <v-divider></v-divider>
      <v-card-actions>
        <v-spacer></v-spacer>
        <v-btn variant="text" @click="showEditEntityDialog = false">
          Cancel
        </v-btn>
        <v-btn color="primary" @click="editEntity()">
          Save
        </v-btn>
      </v-card-actions>
    </v-card>
  </v-dialog>

  <!-- Confirmation accept ror dialog-->
  <v-dialog v-model="showAcceptRORDialog" max-width="400px">
    <v-card>
      <v-card-title class="d-flex justify-center">
        <v-icon class="mr-2">mdi-check</v-icon>
        Confirm ROR Update
      </v-card-title>
      <v-divider></v-divider>
      <v-card-text>
        Are you sure you want to accept the ROR update for {{ selectedRORUpdate?.name }}?
      </v-card-text>
      <v-divider></v-divider>
      <v-card-actions>
        <v-spacer></v-spacer>
        <v-btn variant="text" @click="showAcceptRORDialog = false">
          Cancel
        </v-btn>
        <v-btn color="primary" @click="acceptRORUpdate()">
          Accept
        </v-btn>
      </v-card-actions>
    </v-card>
  </v-dialog>

  <!-- Confirmation delete ror dialog-->
  <v-dialog v-model="showDeleteRORDialog" max-width="400px">
    <v-card>
      <v-card-title class="d-flex justify-center">
        <v-icon class="mr-2">mdi-check</v-icon>
        Confirm ROR Update
      </v-card-title>
      <v-divider></v-divider>
      <v-card-text>
        Are you sure you want to delete the ROR update for {{ selectedRORUpdate?.name }}?
      </v-card-text>
      <v-divider></v-divider>
      <v-card-actions>
        <v-spacer></v-spacer>
        <v-btn variant="text" @click="showDeleteRORDialog = false">
          Cancel
        </v-btn>
        <v-btn color="primary" @click="deleteRORUpdate()">
          Delete
        </v-btn>
      </v-card-actions>
    </v-card>
  </v-dialog>

</template>

<script>
import { useAuthStore } from '@/stores/authStore'
import { useSnackbarStore } from '@/stores/snackbar'
import api from '@/client/api'

export default {
  name: 'Admin',
  data() {
    return {
        isAdmin: false,
        tab: 'user',
        completedUsers: [],
        loadROR: false,
        pendingUsers: [],
        RORUpdateList: [],
        loading: false,
        roleDialog: false,
        selectedUser: null,
        selectedRole: null,
        newDomainName: '',
        showAddDomainDialog: false,
        search: '',
        availableRoles: [],
        headers: [
            { title: 'Last Name', value: 'name', sortable: true },
            { title: 'First Name', value: 'firstname', sortable: true },
            { title: 'Email', value: 'email', sortable: true },
            { title: 'Role', value: 'roles_pretty', sortable: false },
            { title: 'Created At', value: 'createdAt', sortable: true },
            { title: 'Updated At', value: 'updatedAt', sortable: true },
            { title: 'Email Verified', value: 'mailValidation', sortable: true },
            { title: 'Admin Approved', value: 'masterValidation', sortable: true },
            { title: 'Requested Role', value: 'requestedRole', sortable: false },
            { title: 'Actions', value: 'actions', sortable: false },
        ],
        scientificDomainsHeaders: [
          { title: 'Name', value: 'name', sortable: true },
          { title: 'Action', value: 'action', sortable: false },
        ],
        RORHeader: [
          { title: 'Name', value: 'name', sortable: false },
          { title: 'Current ROR', value: 'rORId', sortable: false },
          { title: 'New ROR', value: 'suggestionRORId', sortable: false },
          { title: 'Actions', value: 'action', sortable: false },
        ],
        sortBy: [{ key: 'name', order: 'asc' }],
        sortByUser: [{ key: 'name', order: 'asc' }],
        allScientificDomains: [],
        allEntity: [],
        showEditDomainDialog: false,
        showAddEntityDialog: false,
        showEditEntityDialog: false,
        showDeleteRORDialog: false,
        showAcceptRORDialog: false,
        selectedRORUpdate: null,
        selectedDomainId: null,
        searchScientificDomains: '',
        searchEntity: '',
        entityHeaders: [
          { title: 'Name', value: 'name', sortable: true },
          { title: 'English Name', value: 'enName', sortable: true },
          { title: 'Acronym', value: 'acronym', sortable: true },
          { title: 'ROR ID', value: 'rorId', sortable: true },
          { title: 'Category', value: 'category', sortable: true },
          { title: 'Employer', value: 'employer', sortable: true },
          { title: 'Actions', value: 'action', sortable: false },
        ],
        filteredEntity: [],
        selectedEntity: null,
        newEntityName: '',
        newEntityRORId: '',
        newEntityEnName: '',
        newEntityAcronym: '',
        newEntityEmployerStat: false,
        newEntityCategory: '',
        entityCategories: [],
    }
  },
  computed: {
    authStore() {
      return useAuthStore()
    },
    snackbar() {
      return useSnackbarStore()
    },
    filteredCompletedUsers() {
      if (!this.search) return this.completedUsers
      const searchTerm = this.search.toLowerCase()
      return this.completedUsers.filter(user => {
        return (
          (user.name || '').toLowerCase().includes(searchTerm) ||
          (user.firstname || '').toLowerCase().includes(searchTerm) ||
          (user.email || '').toLowerCase().includes(searchTerm)
        )
      })
    },
    filteredPendingUsers() {
      if (!this.search) return this.pendingUsers
      const searchTerm = this.search.toLowerCase()
      return this.pendingUsers.filter(user => {
        return (
          (user.name || '').toLowerCase().includes(searchTerm) ||
          (user.firstname || '').toLowerCase().includes(searchTerm) ||
          (user.email || '').toLowerCase().includes(searchTerm)
        )
      })
    },
    filteredScientificDomains() {
      if (!this.searchScientificDomains) return this.allScientificDomains
      const searchTerm = this.searchScientificDomains.toLowerCase()
      return this.allScientificDomains.filter(domain => {
        return (domain.name || '').toLowerCase().includes(searchTerm)
      })
    },
    filteredEntity() {
      if (!this.searchEntity) return this.allEntity
      const searchTerm = this.searchEntity.toLowerCase()
      return this.allEntity.filter(entity => {
        return (
          (entity.name || '').toLowerCase().includes(searchTerm) ||
          (entity.enName || '').toLowerCase().includes(searchTerm) ||
          (entity.acronym || '').toLowerCase().includes(searchTerm) ||
          (entity.rorId || '').toLowerCase().includes(searchTerm)
        )
      })
    },
  },
  mounted() {
    this.checkAdminAccess()
    this.fetchUsers()
    this.fetchScientificDomains()
    if (this.isAdmin){
      this.fetchEntity()
      this.fetchCategories()
    }
  },
  methods: {
    openEditEntityDialog(item) {
      this.selectedEntity = item
      this.newEntityName = item?.name ?? ''
      this.newEntityEnName = item?.enName ?? ''
      this.newEntityAcronym = item?.acronym ?? ''
      this.newEntityEmployerStat = item?.employer ?? false
      this.newEntityCategory = item?.category?.id ?? item?.categoryId ?? null
      this.newEntityRORId = item?.rorId ?? null
      this.showEditEntityDialog = true
    },
    openAddEntityDialog() {
      this.selectedEntity = null
      this.newEntityName = ''
      this.newEntityEnName = ''
      this.newEntityAcronym = ''
      this.newEntityEmployerStat = false
      this.newEntityCategory = null
      this.newEntityRORId = ''
      this.showAddEntityDialog = true
    },
    fetchCategories() {
      api.get('/api/entity/allCategories').then(response => {
        this.entityCategories = response.data.categories
      }).catch(error => {
        console.error('Error fetching categories:', error)
        this.snackbar.trigger({
          message: error.response?.data?.error || 'Error loading categories',
          color: 'error',
          icon: 'mdi-close',
        })
      })
    },
    addScientificDomain() {
      api.post('/api/category/add', {
        name: this.newDomainName,
      }).then(() => {
        this.snackbar.trigger({
          message: 'Scientific domain added successfully',
          color: 'success',
          icon: 'mdi-check',
        })
        this.fetchScientificDomains() // Refresh the list to show the new domain
      }).catch(error => {
        console.error('Error adding scientific domain:', error)
        this.snackbar.trigger({
          message: error.response?.data?.error || 'Error adding scientific domain',
          color: 'error',
          icon: 'mdi-close',
        })
      })
      this.showAddDomainDialog = false
      this.newDomainName = ''
    },
    async editScientificDomain() {
      if (!this.selectedDomainId) {
        this.snackbar.trigger({
          message: 'No scientific domain selected',
          color: 'error',
          icon: 'mdi-close',
        })
        return
      }

      try {
        await api.post('/api/category/edit', {
          id: this.selectedDomainId,
          name: this.newDomainName,
        })

        await this.fetchScientificDomains()
        this.showEditDomainDialog = false
        this.newDomainName = ''
        this.snackbar.trigger({
          message: 'Scientific domain updated successfully',
          color: 'success',
          icon: 'mdi-check',
        })
      } catch (error) {
        console.error('Error editing scientific domain:', error)
        this.snackbar.trigger({
          message: error.response?.data?.error || 'Error editing scientific domain',
          color: 'error',
          icon: 'mdi-close',
        })
      }
    },
    addEntity() {
      if (!this.newEntityName || !this.newEntityEnName || this.newEntityEmployerStat === null || !this.newEntityCategory) {
        this.snackbar.trigger({
          message: 'Please fill in all required fields',
          color: 'error',
          icon: 'mdi-close',
        })
        return
      }
      api.post('/api/entity/add', {
        name: this.newEntityName,
        enName: this.newEntityEnName,
        acronym: this.newEntityAcronym? this.newEntityAcronym : null,
        employer: this.newEntityEmployerStat,
        category: this.newEntityCategory,
        rorId: this.newEntityRORId? this.newEntityRORId : null,
      }).then(() => {
        this.snackbar.trigger({
          message: 'Entity added successfully',
          color: 'success',
          icon: 'mdi-check',
        })
        this.fetchEntity() // Refresh the list to show the new entity
      }).catch(error => {
        console.error('Error adding entity:', error)
        this.snackbar.trigger({
          message: error.response?.data?.message || 'Error adding entity',
          color: 'error',
          icon: 'mdi-close',
        })
      })
      this.newEntityName = ''
      this.newEntityEnName = ''
      this.newEntityAcronym = ''
      this.newEntityEmployerStat = null
      this.newEntityCategory = ''
      this.newEntityRORId = ''
      this.showAddEntityDialog = false
    },
    editEntity(){
      if (!this.selectedEntity) {
        this.snackbar.trigger({
          message: 'No entity selected',
          color: 'error',
          icon: 'mdi-close',
        })
        return
      }

      if (!this.newEntityName || !this.newEntityEnName || this.newEntityEmployerStat === null || !this.newEntityCategory) {
        this.snackbar.trigger({
          message: 'Please fill in all required fields',
          color: 'error',
          icon: 'mdi-close',
        })
        return
      }

      api.post('/api/entity/edit', {
        id: this.selectedEntity.id,
        name: this.newEntityName,
        enName: this.newEntityEnName,
        acronym: this.newEntityAcronym? this.newEntityAcronym : null,
        employer: this.newEntityEmployerStat,
        category: this.newEntityCategory,
        rorId: this.newEntityRORId? this.newEntityRORId : null,
      }).then(() => {
        this.snackbar.trigger({
          message: 'Entity updated successfully',
          color: 'success',
          icon: 'mdi-check',
        })
        this.fetchEntity() // Refresh the list to show the updated entity
      }).catch(error => {
        console.error('Error editing entity:', error)
        this.snackbar.trigger({
          message: error.response?.data?.error || 'Error editing entity',
          color: 'error',
          icon: 'mdi-close',
        })
      })
      this.newEntityName = ''
      this.newEntityEnName = ''
      this.newEntityAcronym = ''
      this.newEntityEmployerStat = null
      this.newEntityCategory = ''
      this.newEntityRORId = ''
      this.showEditEntityDialog = false
    },
    openEditDomainDialog(item) {
      this.selectedDomainId = item?.id ?? null
      this.newDomainName = item?.name ?? ''
      this.showEditDomainDialog = true
    },
    fetchScientificDomains() {
      api.get('/api/category/all').then(response => {
        this.allScientificDomains = response.data.categories
      }).catch(error => {
        console.error('Error fetching scientific domains:', error)
        this.snackbar.trigger({
          message: error.response?.data?.error || 'Error loading scientific domains',
          color: 'error',
          icon: 'mdi-close',
        })
      })
    },
    fetchEntity() {
      api.get('/api/entity/all').then(response => {
        this.allEntity = response.data.entities
      }).catch(error => {
        console.error('Error fetching entities:', error)
        this.snackbar.trigger({
          message: error.response?.data?.error || 'Error loading entities',
          color: 'error',
          icon: 'mdi-close',
        })
      })
    },
    fetchRORUpdate() {
      this.loadROR = true
      api.get('/api/ror/update').then(response => {
        this.RORUpdateList = response.data
      }).catch(error => {
        console.error('Error fetching ROR updates:', error)
        this.snackbar.trigger({
          message: error.response?.data?.error || 'Error loading ROR updates',
          color: 'error',
          icon: 'mdi-close',
        })
      }).finally(() => {
        this.loadROR = false
      })
    },
    acceptRORUpdate() {
      this.showAcceptRORDialog = false
      api.post('/api/ror/update/accept', {
        name: this.selectedRORUpdate.name,
      }).then(() => {
        this.snackbar.trigger({
          message: 'ROR update accepted successfully',
          color: 'success',
          icon: 'mdi-check',
        })
        this.fetchRORUpdate() // Refresh the list to show the updated ROR
      }).catch(error => {
        console.error('Error accepting ROR update:', error)
        this.snackbar.trigger({
          message: error.response?.data?.error || 'Error accepting ROR update',
          color: 'error',
          icon: 'mdi-close',
        })
      })
    },
    deleteRORUpdate() {
      this.showDeleteRORDialog = false
      api.post('/api/ror/update/delete', {
        name: this.selectedRORUpdate.name,
      }).then(() => {
        this.snackbar.trigger({
          message: 'ROR update deleted successfully',
          color: 'success',
          icon: 'mdi-check',
        })
        this.fetchRORUpdate() // Refresh the list to show the updated ROR
      }).catch(error => {
        console.error('Error deleting ROR update:', error)
        this.snackbar.trigger({
          message: error.response?.data?.error || 'Error deleting ROR update',
          color: 'error',
          icon: 'mdi-close',
        })
      })
    },
    startUpdateSearch() {
      this.loadROR = true
      api.post('/api/ror/update/search', {}).then(() => {
        this.snackbar.trigger({
          message: 'ROR update search completed successfully',
          color: 'success',
          icon: 'mdi-check',
        })
        this.fetchRORUpdate() // Refresh the list to show the updated ROR
      }).catch(error => {
        console.error('Error starting ROR update search:', error)
        this.loadROR = false
        this.fetchRORUpdate() // Refresh the list to show the updated ROR
        this.snackbar.trigger({
          message: error.response?.data?.error || 'Error running ROR update search',
          color: 'error',
          icon: 'mdi-close',
        })
      })
    },
    prettyRoles(roles) {
      if (!roles || !Array.isArray(roles)) return []
      return roles
        .filter(role => role.toLowerCase() !== 'role_verified')
        .map(role => role.replace('ROLE_', '').toLowerCase())
    },
    checkAdminAccess() {
      if (this.authStore.user.roles.includes('ROLE_ADMIN')){
        this.availableRoles = ['researcher', 'reviewer', 'restricted admin', 'admin']
        this.isAdmin=true
      }
      else if (this.authStore.user.roles.includes('ROLE_RESTRICTED_ADMIN')){
        this.availableRoles = ['researcher', 'reviewer', 'restricted admin']
        this.isAdmin=false
      }
      else{
        this.$router.push('/')
      }
    },
    async fetchUsers() {
      this.loading = true
      try {
        let users= []
        let pageSize=1000
        let page=0
        let total
        do {
          let response =""
          page=page+1
          if (this.authStore.user.roles.includes('ROLE_RESTRICTED_ADMIN')){
            response = await api.get('/api/admin/users', {params: { all: false, pageSize: pageSize, page: page}})
          }
          else {
            response = await api.get('/api/admin/users', {params: { all: true, pageSize: pageSize, page: page}})
          }
          
          total=response.data.total
          users = users.concat(response.data.users)
        } while(total/pageSize>=page)
        // add a real boolean used for sorting/display and a roleSortKey
        users = users.map(u => {
          const roles = Array.isArray(u.roles) ? u.roles : [];
          const isEmptyOrVerified = (!roles || roles.length === 0) || (roles.length === 1 && roles[0] === 'ROLE_VERIFIED');
          return {
            ...u,
            masterValidation: Array.isArray(u.roles) && u.roles.includes('ROLE_VERIFIED'),
            roleSortKey: isEmptyOrVerified ? 0 : 1
          }
        })

        // Devide user by needing action and not needing action
        this.pendingUsers = users.filter(u => u.roleSortKey === 0 || !u.masterValidation)
        this.completedUsers = users.filter(u => u.roleSortKey === 1 && u.masterValidation)

      } catch (error) {
        console.error('Error fetching users:', error)
        this.snackbar.trigger({
          message: error.response?.data?.error || 'Error loading users',
          color: 'error',
          icon: 'mdi-close',
        })
      } finally {
        this.loading = false
      }
    },
    openRoleDialog(user) {
      this.selectedUser = user
      this.selectedRole = this.getDialogRoleFromUser(user)
      this.roleDialog = true
    },
    getDialogRoleFromUser(user) {
      const roles = Array.isArray(user?.roles) ? user.roles : []

      if (roles.includes('ROLE_ADMIN')) return 'admin'
      if (roles.includes('ROLE_RESTRICTED_ADMIN')) return 'restricted admin'
      if (roles.includes('ROLE_REVIEWER')) return 'reviewer'
      if (roles.includes('ROLE_RESEARCHER')) return 'researcher'

      return null
    },
    async updateUserRole() {
      try {
        await api.patch('/api/user/role', {
          email: this.selectedUser.email,
          role: this.selectedRole==='scientific officer' ? 'ROLE_RESTRICTED_ADMIN' : this.selectedRole,
        }).then(res => {
          this.roleDialog = false
          this.snackbar.trigger({
            message: 'Role updated successfully',
            color: 'success',
            icon: 'mdi-check',
          })
          this.fetchUsers()
        })
      } catch (error) {
        console.error('Error updating roles:', error)
        this.snackbar.trigger({
          message: error.response?.data?.error || 'Error updating role',
          color: 'error',
          icon: 'mdi-close',
        })
      }
    },
    async deleteUser(email) {
      if (!confirm('Are you sure you want to delete this user?')) {
        return
      }
      try {
        await api.delete('/api/user', {
          data: { email }
        }).then(res => {
          this.snackbar.trigger({
            message: 'User deleted successfully',
            color: 'success',
            icon: 'mdi-check',
          })
        })
        this.fetchUsers()
      } catch (error) {
        console.error('Error deleting user:', error)
        this.snackbar.trigger({
          message: error.response?.data?.error || 'Error deleting user',
          color: 'error',
          icon: 'mdi-close',
        })
      }
    },
    async approveUser(email) {
      try {
        const response = await api.patch('/api/user/validate', {
          email: email,
        }).then (res => {
          this.snackbar.trigger({
            message: 'User approved successfully',
            color: 'success',
            icon: 'mdi-check',
          })
          this.fetchUsers()
        })
      } catch (error) {
        console.error('Error approving user:', error)
        this.snackbar.trigger({
          message: error.response?.data?.error || 'Error approving user',
          color: 'error',
          icon: 'mdi-close',
        })
      }
    },
    openAuthorPage(event, row) {
      this.$router.push({ name: 'AuthorPage', params: { id: row.item.id } })
    },
  },
}

</script>

<style scoped>

h1 {
  margin-bottom: 20px;
}

.role-item {
  border-radius: 4px;
  margin-bottom: 8px;
  transition: background-color 0.2s;
  cursor: pointer;
}

.role-item:hover {
  background-color: #424242;
}

.selected-role {
  border-left: 4px solid #2196f3;
}

.admin-role {
  color: #FF5252;
  font-weight: 600;
}
</style>