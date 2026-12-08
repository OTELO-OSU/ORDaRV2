<template>
  <v-container fluid class="py-8" @input.capture="markUserInteracted" @change.capture="markUserInteracted">
    <v-card-title class="text-h4 text-center" v-if="file_workflow === 'addData'">
      <v-icon class="mr-2">mdi-database-plus</v-icon>
      Add New Dataset
    </v-card-title>
    <v-card-title class="text-h4 text-center" v-if="file_workflow === 'modifyData'">
      <v-icon class="mr-2" justify="center">mdi-database-plus</v-icon>
      Edit Dataset
    </v-card-title>
    <v-card-subtitle class="mb-4">
      <u><b>Instructions :</b></u>
      <p>Please fill out the form below to submit your dataset. Fields marked with a red * are required.</p>
      <p>
        You can not submit the form if the title is a duplicate of an existing dataset. In this case, an error message
        will indicate the issue and you will have the possibility to view the existing dataset with the same title or
        file name.
      </p>
      <p>
        You will see the same message for file name duplicates. However, you will still be able to submit the dataset.
      </p>
      <p>
        The percentage for each section corresponds to the percentage of required fields that have been filled.
      </p>
      <p>
        All file formats are accepted but only some are viewable online (PDF, PNG, TXT, JPEG, XLS).
      </p>
      <p>
        The only accepted coordinate system for the sampling points is WGS84 Greenwich.
      </p>
      <p v-if="file_workflow === 'addData'">
        When you start typing in any field, a draft is created and automaticaly saved for every modification.
      </p>
      <p>
        Please note that if you are editing an existing dataset, the changes will NOT be saved automatically.
      </p>
    </v-card-subtitle>

    <div class="d-flex justify-right align-right">
      <v-spacer></v-spacer>
      <v-btn prepend-icon="mdi-auto-fix" color="green-darken-4" class="ma-1" text @click="autoLoadMetadataHelp">
        Find template <a href="/help" target="_blank"></a>
      </v-btn>
      <v-btn size="x-small" icon="mdi-help-circle" variant="text" @click="handleShowAutoload" class="mt-4">
      </v-btn>
    </div>

    <v-row>
      <v-col cols="12">
        <div class="pt-6">
          <!-- Loading state -->
          <v-progress-linear v-if="loading" indeterminate class="mb-4"></v-progress-linear>

          <!-- Dataset submission form -->
          <v-form ref="form" @submit.prevent="submitDataset">
            <!-- Main Metadata Panel -->
            <v-expansion-panels ref="expansionPanelsRef" v-model="openPanel" class="mb-6" variant="popout">
              <!-- GENERAL INFORMATION PANEL -->
              <v-expansion-panel>
                <v-expansion-panel-title>
                  <v-icon class="mr-2" color="blue-darken-4">mdi-information</v-icon>
                  <span class="text-subtitle-1 font-weight-bold">General Information</span>
                  <span v-if="isPanelMarkedMissing('General Information')" class="panel-missing-indicator">->missing
                    field(s)</span>
                  <v-spacer></v-spacer>
                  <div class="completion-bar-container ml-2">
                    <v-progress-linear color="blue-darken-4" striped :value="generalInfoPercentage"
                      :model-value="generalInfoPercentage" height="24">
                      <template #default>
                        <span class="completion-text">{{ generalInfoPercentage }}%</span>
                      </template>
                    </v-progress-linear>
                  </div>
                </v-expansion-panel-title>
                <v-expansion-panel-text>
                  <div class="mb-4">

                    <!-- Title -->
                    <v-text-field v-model="formData.title" label="Title *" prepend-inner-icon="mdi-text"
                      :rules="[rules.required(), rules.safeCharacters(), rules.maxLength(200, 'Title'), titleDuplicateRule]"
                      :maxlength="200" counter class="mb-4 is-required"></v-text-field>
                    <div v-if="titleDuplicateMessage" class="mb-2 d-flex align-center">
                      <v-alert dense text type="error" class="flex-grow-1">{{ titleDuplicateMessage }}</v-alert>
                      <v-btn text small color="primary" class="ml-2" v-if="titleDuplicateDataset"
                        @click.prevent="openDatasetInNewTab(titleDuplicateDataset)">View dataset</v-btn>
                    </div>

                    <!-- Subtitle -->
                    <v-text-field v-model="formData.subtitle" label="Subtitle" prepend-inner-icon="mdi-text"
                      :rules="[rules.safeCharacters(), rules.maxLength(100)]" :maxlength="100" counter class="mb-4"></v-text-field>

                    <!-- Project -->
                    <v-text-field v-model="formData.project" label="Project name" prepend-inner-icon="mdi-text"
                      :rules="[rules.safeCharacters(), rules.maxLength(100)]" :maxlength="100" counter class="mb-4"></v-text-field>

                    <!-- Language -->
                    <v-select v-model="formData.language" label="Language *" :items="languages"
                      prepend-inner-icon="mdi-translate" :rules="[rules.required()]" class="mb-4 is-required"
                      :menu-props="{ closeOnContentClick: true }"></v-select>

                    <!-- Description -->
                    <v-textarea v-model="formData.description" label="Description *" prepend-inner-icon="mdi-text-box"
                      :rules="[rules.required(), rules.safeCharacters(), rules.maxLength(1500, 'Description')]" rows="4"
                      :maxlength="1500" counter class="mb-4 is-required"></v-textarea>

                    <!-- Scientific Domains -->
                    <div class="mb-6 pa-4 border-light rounded">
                      <div class="d-flex align-center mb-4">
                        <h5 class="text-body-2 mb-0 font-weight-bold">Scientific Domains</h5>
                        <v-btn variant="text" size="small" title="Request a new scientific domain"
                          @click.stop="requestScientificDomain">
                          <v-icon size="small">mdi-help-circle</v-icon>
                        </v-btn>
                        <v-spacer></v-spacer>
                        <v-btn size="small" color="primary" prepend-icon="mdi-plus" @click.stop="addScientificDomain">
                          Add Domain
                        </v-btn>
                      </div>

                      <div v-for="(domain, index) in formData.scientificDomains" :key="index" class="mb-3 d-flex gap-2">
                        <v-select v-model="formData.scientificDomains[index]" label="Scientific Domain *"
                          :items="scientificDomains" item-title="name" item-value="id" prepend-inner-icon="mdi-flask"
                          :rules="[rules.required()]" class="flex-grow-1 is-required"></v-select>
                        <v-btn v-if="formData.scientificDomains.length > 1" icon size="small" variant="text" color="error"
                          @click.stop="removeScientificDomain(index)" class="mt-1">
                          <v-icon>mdi-delete</v-icon>
                        </v-btn>
                      </div>
                    </div>

                    <!-- Keywords -->
                    <div class="mb-4 pa-4 border-light rounded">
                      <div class="d-flex align-center mb-4">
                        <h5 class="text-body-2 mb-0 font-weight-bold">Keywords</h5>
                        <v-btn size="small" class="ml-2" color="primary" prepend-icon="mdi-auto-fix" @click.stop="generateKeywords">
                          Suggest Keywords
                        </v-btn>
                        <v-spacer></v-spacer>
                        <v-btn size="small" color="primary" prepend-icon="mdi-plus" @click.stop="addKeyword">
                          Add Keyword
                        </v-btn>
                      </div>

                    <div v-for="(keyword, index) in formData.keywords" :key="index" class="mb-3">
                      <div class="d-flex gap-2">
                        <v-combobox v-model="formData.keywords[index]"
                          :items="keywordMenuOpenIndex === index ? keywordAutocompleteItems : []"
                          label="Keyword"
                          prepend-inner-icon="mdi-tag" :rules="[rules.safeCharacters(), rules.maxLength(100)]"
                          :maxlength="100" :loading="keywordAutocompleteLoading" class="flex-grow-1" no-filter clearable
                          :hide-no-data="false"
                          :no-data-text="keywordAutocompleteNoDataText"
                          @focus="onKeywordInputFocus(index)"
                          @click:control="onKeywordInputFocus(index)"
                          @update:search="onKeywordTyped(index, $event)"
                          @update:menu="onKeywordMenuUpdate"
                          @blur="onKeywordBlur(index)">
                        </v-combobox>
                        <v-btn v-if="formData.keywords.length > 1" icon size="small" variant="text" color="error"
                          @click.stop="removeKeyword(index)" class="mt-1">
                          <v-icon>mdi-delete</v-icon>
                        </v-btn>
                      </div>
                      <div v-if="keywordCheckErrors[index]" class="mb-3 d-flex align-center">
                        <v-alert dense text type="error" class="flex-grow-1">{{ keywordCheckErrors[index] }}</v-alert>
                      </div>
                    </div>
                    </div>

                    <!-- Citation DOI -->
                    <div class="mb-4 pa-4 border-light rounded">
                      <div class="d-flex align-center mb-4">
                        <h5 class="text-body-2 mb-0 font-weight-bold">Citation DOI</h5>
                        <v-spacer></v-spacer>
                        <v-btn size="small" color="primary" prepend-icon="mdi-plus" @click.stop="addCitationDoi">
                          Add DOI
                        </v-btn>
                      </div>

                      <div v-for="(citationItem, index) in formData.citationDoi" :key="index" class="mb-4 pa-3 bg-light rounded">
                        <div class="d-flex justify-space-between align-center mb-3">
                          <span class="text-body-2 font-weight-bold">Citation {{ index + 1 }}</span>
                          <v-btn v-if="formData.citationDoi.length > 1" icon size="small" variant="text" color="error"
                            @click.stop="removeCitationDoi(index)">
                            <v-icon>mdi-delete</v-icon>
                          </v-btn>
                        </div>
                        <v-row>
                          <v-col cols="12">
                            <v-text-field v-model="formData.citationDoi[index].doi"
                              label="DOI of article using the data" prepend-inner-icon="mdi-link"
                              :rules="[rules.doiValide()]"></v-text-field>
                          </v-col>
                        </v-row>
                        <v-row>
                          <v-col cols="12" sm="6">
                            <v-text-field v-model="formData.citationDoi[index].author"
                              label="Author(s) (Optional)" prepend-inner-icon="mdi-account-multiple"
                              :rules="[rules.safeCharacters(), rules.maxLength(200)]" :maxlength="200"></v-text-field>
                          </v-col>
                          <v-col cols="12" sm="6">
                            <v-text-field v-model="formData.citationDoi[index].title"
                              label="Publication Title (Optional)" prepend-inner-icon="mdi-text"
                              :rules="[rules.safeCharacters(), rules.maxLength(500)]" :maxlength="500"></v-text-field>
                          </v-col>
                        </v-row>
                      </div>
                    </div>

                    <!-- GRANTID -->
                    <div class="d-flex gap-2 mb-4 align-center">
                      <v-text-field v-model="formData.grantid" label="GRANTID (Project/Research Document)"
                        prepend-inner-icon="mdi-file-document" :rules="[rules.grantid()]"
                        class="flex-grow-1"></v-text-field>
                      <v-btn size="small" icon variant="text" @click="showAbbreviationExplain('GRANTID')"
                        title="What is GRANTID?" class="mb-6">
                        <v-icon size="small">mdi-help-circle</v-icon>
                      </v-btn>
                    </div>

                  </div>
                </v-expansion-panel-text>
              </v-expansion-panel>

              <!-- SCIENTIFIC & INSTITUTIONAL INFORMATION PANEL -->
              <v-expansion-panel>
                <v-expansion-panel-title>
                  <v-icon class="mr-2" color="red-darken-4">mdi-flask</v-icon>
                  <span class="text-subtitle-1 font-weight-bold">Institutional Information</span>
                  <span v-if="isPanelMarkedMissing('Institutional Information')"
                    class="panel-missing-indicator">->missing
                    field(s)</span>
                  <v-spacer></v-spacer>
                  <div class="completion-bar-container ml-2">
                    <v-progress-linear color="red-darken-4" striped :model-value="institutionalInfoPercentage"
                      :value="institutionalInfoPercentage" height="24" class="completion-bar">
                      <template #default>
                        <span class="completion-text">{{ institutionalInfoPercentage }}%</span>
                      </template>
                    </v-progress-linear>
                  </div>
                </v-expansion-panel-title>
                <v-expansion-panel-text>
                  <div class="mb-4">
                    <div class="d-flex justify-space-between align-center mb-4">
                      <!-- Publisher -->
                      <InstitutionTreeSelect v-model="formData.publisher" :tree="publisherTree" :label="'Publisher *'"
                        :required="false" />
                      <v-btn variant="text" size="small" title="Request a new entity" class="mb-4"
                        @click.stop="showEntityDialog=true">
                      <v-icon size="small">mdi-help-circle</v-icon>
                      </v-btn>
                    </div>
                    
                    <!-- Funding -->
                    <div class="mb-4 pa-4 border-light rounded">
                      <div class="d-flex align-center mb-4">
                        <h5 class="text-body-2 mb-0 font-weight-bold">Funders</h5>
                          <v-btn variant="text" size="small" title="Request a new entity"
                            @click.stop="showEntityDialog=true">
                          <v-icon size="small">mdi-help-circle</v-icon>
                        </v-btn>
                        <v-spacer></v-spacer>
                        <v-btn size="small" color="primary" prepend-icon="mdi-plus" @click="addFunding">
                          Add Funding
                        </v-btn>
                      </div>

                      <div v-for="(fundings, index) in formData.fundings" :key="index" class="mb-3 d-flex gap-2">
                        <InstitutionTreeSelect v-model="formData.fundings[index]" :tree="fundersTree" :label="'Funder'"
                          :required="false" />
                        <v-btn v-if="formData.fundings.length > 1" icon size="small" variant="text" color="error"
                          @click.stop="removeFunding(index)" class="mt-1">
                          <v-icon>mdi-delete</v-icon>
                        </v-btn>
                      </div>
                    </div>

                  </div>
                </v-expansion-panel-text>
              </v-expansion-panel>

              <!-- CONTRIBUTOR PANEL -->
              <v-expansion-panel>
                <v-expansion-panel-title>
                  <v-icon class="mr-2" color="orange-darken-4">mdi-account-multiple</v-icon>
                  <span class="text-subtitle-1 font-weight-bold">Contributors</span>
                  <span v-if="isPanelMarkedMissing('Contributors')" class="panel-missing-indicator">->missing field(s)</span>
                  <v-spacer></v-spacer>
                  <div class="completion-bar-container ml-2">
                    <v-progress-linear color="orange-darken-4" striped :model-value="authorsPercentage"
                      :value="authorsPercentage" height="24" class="completion-bar">
                      <template #default>
                        <span class="completion-text">{{ authorsPercentage }}%</span>
                      </template>
                    </v-progress-linear>
                  </div>
                </v-expansion-panel-title>
                <v-expansion-panel-text>
                  <div class="mb-4">
                    <div class="d-flex align-center justify-space-between mb-4">
                      <span class="text-body-2 font-weight-bold">Authors</span>
                      <v-btn size="small" color="primary" prepend-icon="mdi-plus" @click="addAuthor">
                        Add Author
                      </v-btn>
                    </div>

                    <div v-for="(author, index) in formData.authors" :key="index"
                      class="mb-6 pa-4 border-light rounded">
                      <div class="d-flex justify-space-between align-center mb-4">
                        <span class="text-body-2 font-weight-bold">Author {{ index + 1 }}</span>
                        <v-btn v-if="formData.authors.length > 1 && index!==0" icon size="small" variant="text" color="error"
                          @click.stop="removeAuthor(index)">
                          <v-icon>mdi-delete</v-icon>
                        </v-btn>
                      </div>

                      <v-row>
                        <v-col cols="12" sm="6">
                          <v-combobox :model-value="author.firstname"
                            :search="getAuthorAutocompleteSearch(index, 'firstname', author.firstname)"
                            @update:search="onAuthorAutocompleteSearch(index, 'firstname', $event)"
                            @update:modelValue="onAuthorAutocompleteSelect(index, 'firstname', $event)"
                            label="First Name *"
                            :items="isAuthorAutocompleteQueryReady(index, 'firstname') ? getAuthorAutocompleteItems(index, 'firstname') : []"
                            item-title="label" item-value="value" return-object prepend-inner-icon="mdi-account"
                            :rules="[rules.required(), rules.safeCharacters(), rules.maxLength(100)]"
                            :maxlength="100" :loading="isAuthorAutocompleteLoading(index)"
                            :hide-no-data="!isAuthorAutocompleteQueryReady(index, 'firstname')"
                            :no-data-text="isAuthorAutocompleteQueryReady(index, 'firstname') ? 'No matching users found' : 'Type at least 2 characters'"
                            no-filter clearable class="is-required"></v-combobox>
                        </v-col>
                        <v-col cols="12" sm="6">
                          <v-combobox :model-value="author.lastname"
                            :search="getAuthorAutocompleteSearch(index, 'lastname', author.lastname)"
                            @update:search="onAuthorAutocompleteSearch(index, 'lastname', $event)"
                            @update:modelValue="onAuthorAutocompleteSelect(index, 'lastname', $event)"
                            label="Last Name *"
                            :items="isAuthorAutocompleteQueryReady(index, 'lastname') ? getAuthorAutocompleteItems(index, 'lastname') : []"
                            item-title="label" item-value="value" return-object prepend-inner-icon="mdi-account"
                            :rules="[rules.required(), rules.safeCharacters(), rules.maxLength(100)]"
                            :maxlength="100" :loading="isAuthorAutocompleteLoading(index)"
                            :hide-no-data="!isAuthorAutocompleteQueryReady(index, 'lastname')"
                            :no-data-text="isAuthorAutocompleteQueryReady(index, 'lastname') ? 'No matching users found' : 'Type at least 2 characters'"
                            no-filter clearable class="is-required"></v-combobox>
                        </v-col>
                      </v-row>
                      <v-combobox :model-value="author.email"
                        :search="getAuthorAutocompleteSearch(index, 'email', author.email)"
                        @update:search="onAuthorAutocompleteSearch(index, 'email', $event)"
                        @update:modelValue="onAuthorAutocompleteSelect(index, 'email', $event)" label="Email *"
                        :items="isAuthorAutocompleteQueryReady(index, 'email') ? getAuthorAutocompleteItems(index, 'email') : []"
                        item-title="label" item-value="value" return-object prepend-inner-icon="mdi-email"
                        :rules="[rules.required(), rules.email(), rules.maxLength(100)]" :maxlength="100" :loading="isAuthorAutocompleteLoading(index)"
                        :hide-no-data="!isAuthorAutocompleteQueryReady(index, 'email')"
                        :no-data-text="isAuthorAutocompleteQueryReady(index, 'email') ? 'No matching users found' : 'Type at least 2 characters'"
                        no-filter clearable class="mb-4 is-required"></v-combobox>
                      <div class="d-flex justify-space-between align-center mb-4">
                        <InstitutionTreeSelect v-model="author.institution" :tree="institutionsTree"
                        :label="'Institution *'" :required="true" />
                        <v-btn variant="text" icon size="small" title="Request a new entity" class="mb-4"
                          @click.stop="showEntityDialog=true">
                        <v-icon size="small">mdi-help-circle</v-icon>
                      </v-btn>
                      </div>
                      <div class="d-flex gap-2 align-center">
                        <v-combobox :model-value="author.orcid"
                          :search="getAuthorAutocompleteSearch(index, 'orcid', author.orcid)"
                          @update:search="onAuthorAutocompleteSearch(index, 'orcid', $event)"
                          @update:modelValue="onAuthorAutocompleteSelect(index, 'orcid', $event)"
                          label="ORCID (Optional)"
                          :items="isAuthorAutocompleteQueryReady(index, 'orcid') ? getAuthorAutocompleteItems(index, 'orcid') : []"
                          item-title="label" item-value="value" return-object prepend-inner-icon="mdi-alpha-o-circle"
                          :rules="[rules.safeCharacters(), rules.orcdi()]" placeholder="0000-0000-0000-0000"
                          :loading="isAuthorAutocompleteLoading(index)"
                          :hide-no-data="!isAuthorAutocompleteQueryReady(index, 'orcid')"
                          :no-data-text="isAuthorAutocompleteQueryReady(index, 'orcid') ? 'No matching users found' : 'Type at least 2 characters'"
                          no-filter clearable class="flex-grow-1 mb-4"></v-combobox>
                        <v-btn size="small" icon variant="text" @click="showAbbreviationExplain('ORCID')"
                          title="What is ORCID?" class="mb-6">
                          <v-icon size="small">mdi-help-circle</v-icon>
                        </v-btn>
                      </div>
                    </div>
                      <div class="d-flex align-center justify-space-between mb-4">
                        <span class="text-body-2 font-weight-bold">Other contributors (optional)</span>
                        <v-btn size="small" color="primary" prepend-icon="mdi-plus"
                          @click="formData.contributors.push({ firstname: '', lastname: '', email: '', institution: '', orcid: '' })">
                          Add Contributor
                        </v-btn>
                      </div>
                      <div v-for="(contributor, index) in formData.contributors" :key="'contributor-' + index"
                        class="mb-6 pa-4 border-light rounded">
                        <div class="d-flex justify-space-between align-center mb-4">
                          <span class="text-body-2 font-weight-bold">Contributor {{ index + 1 }}</span>
                          <v-btn icon size="small" variant="text" color="error" @click.stop="formData.contributors.splice(index, 1)">
                            <v-icon>mdi-delete</v-icon>
                          </v-btn>
                        </div>
                        <v-row>
                          <v-col cols="12" sm="6">
                            <v-text-field v-model="contributor.firstname" class="is-required" label="First Name *" :rules="[contributorFieldRequired(contributor, 'firstname'), rules.safeCharacters(), rules.maxLength(100)]" :maxlength="100" />
                          </v-col>
                          <v-col cols="12" sm="6">
                            <v-text-field v-model="contributor.lastname" class="is-required" label="Last Name *" :rules="[contributorFieldRequired(contributor, 'lastname'), rules.safeCharacters(), rules.maxLength(100)]" :maxlength="100" />
                          </v-col>
                        </v-row>
                        <v-text-field v-model="contributor.email" label="Email" :rules="[rules.email(), rules.maxLength(100)]" :maxlength="100" class="mb-4" />
                        <div class="d-flex justify-space-between align-center mb-4">
                          <InstitutionTreeSelect v-model="contributor.institution" :tree="institutionsTree" label="Institution" :required="false" />
                          <v-btn variant="text" icon size="small" title="Request a new entity" class="mb-4" @click.stop="showEntityDialog=true">
                            <v-icon size="small">mdi-help-circle</v-icon>
                          </v-btn>
                        </div>
                        <v-text-field v-model="contributor.orcid" label="ORCID (Optional)" :rules="[rules.safeCharacters(), rules.orcdi()]" placeholder="0000-0000-0000-0000" />
                        <v-select v-model="contributor.type" label="Role *" :items="contributorType" multiple
                          prepend-inner-icon="mdi-file-document" :rules="[contributorFieldRequired(contributor, 'type')]"
                          class="mb-4 is-required"></v-select>
                    </div>
                  </div>
                </v-expansion-panel-text>
              </v-expansion-panel>

              <!-- SAMPLE INFORMATION PANEL -->
              <v-expansion-panel>
                <v-expansion-panel-title>
                  <v-icon class="mr-2" color="red-darken-4">mdi-microscope</v-icon>
                  <span class="text-subtitle-1 font-weight-bold">Sample Information</span>
                  <span v-if="isPanelMarkedMissing('Sample Information')" class="panel-missing-indicator">->missing
                    field(s)</span>
                  <v-spacer></v-spacer>
                  <div class="completion-bar-container ml-2">
                  </div>
                </v-expansion-panel-title>
                <v-expansion-panel-text>
                  <div>
                    <!-- Sample Details -->
                    <div class="mb-6 pa-4 border-light rounded">
                      <h5 class="text-body-2 mb-2 font-weight-bold">Sample Details</h5>
                      <div v-if="hasSampleInformation">
                        <div class="d-flex gap-2 align-center">
                          <v-text-field v-model="formData.igsn" label="IGSN of Analyzed Samples" hide-details="auto"
                            prepend-inner-icon="mdi-dna" :rules="[rules.igsn()]" class="flex-grow-1"></v-text-field>
                          <v-btn size="small" icon variant="text" @click="showAbbreviationExplain('IGSN')"
                            title="What is IGSN?" class="mb-6">
                            <v-icon size="small">mdi-help-circle</v-icon>
                          </v-btn>
                        </div>
                      </div>

                      <div class="mb-4 mt-4">
                        <div class="d-flex align-center mb-2">
                          <h5 class="text-body-2 font-weight-bold">Sample Types</h5>
                          <v-spacer></v-spacer>
                          <v-btn size="small" color="primary" prepend-icon="mdi-plus" @click.stop="addSampleType">
                            Add Sample Type
                          </v-btn>
                        </div>
                        <div v-for="(sample, index) in formData.sampleType" :key="index"
                          class="mb-3 d-flex align-center gap-2">
                          <v-text-field v-model="formData.sampleType[index]" label="Sample Type"
                            prepend-inner-icon="mdi-tag" :rules="[rules.safeCharacters(), rules.maxLength(100)]" :maxlength="100" class="flex-grow-1"
                            hide-details="auto"></v-text-field>
                          <v-btn v-if="formData.sampleType.length > 1" variant="text" color="error" icon
                            @click.stop="removeSampleType(index)">
                            <v-icon>mdi-delete</v-icon>
                          </v-btn>
                        </div>
                      </div>

                      <div>
                        <div class="d-flex align-center mt-4">
                          <h5 class="text-body-2 mb-0 font-weight-bold">Sample Date Format</h5>
                        </div>
                        <v-radio-group v-model="formData.sampleDateType" hide-details>
                          <v-radio label="Date" value="date"></v-radio>
                          <v-radio label="Period" value="period"></v-radio>
                        </v-radio-group>
                      </div>

                      <div>
                        <div class="d-flex align-center">
                          <h5 class="text-body-2 mb-0 font-weight-bold">Sample Dates</h5>
                          <v-spacer></v-spacer>
                          <v-btn v-if="formData.sampleDateType === 'date'" size="small" color="primary" prepend-icon="mdi-plus" @click="addSampleDate">Add
                            Date</v-btn>
                          <v-btn v-else size="small" color="primary" prepend-icon="mdi-plus" @click="addSamplePeriod">Add
                            Period</v-btn>
                        </div>
                        <div v-if="formData.sampleDateType === 'date'">
                          <div v-for="(date, idx) in formData.sampleDate" :key="'sample-date-' + idx"
                            class="d-flex align-center mb-2 gap-2">
                            <v-menu v-model="menuSampleDate[idx]" :close-on-content-click="false"
                              transition="scale-transition" offset-y min-width="290">
                              <template #activator="{ props }">
                                <v-text-field v-model="formData.sampleDate[idx]" label="Sampling Date"
                                  prepend-inner-icon="mdi-calendar" readonly v-bind="props" class="mt-2" hide-details="auto"></v-text-field>
                              </template>
                              <v-card flat>
                                <v-date-picker v-model="formData.sampleDate[idx]" weekday-format="short" landscape
                                  color="yellow-darken-3"
                                  @update:modelValue="val => { formData.sampleDate[idx] = formatToYMD(val); menuSampleDate[idx] = false }" />
                              </v-card>
                            </v-menu>
                            <v-btn icon color="error" variant="text" @click.stop="removeSampleDate(idx)"
                              v-if="formData.sampleDate.length > 1">
                              <v-icon>mdi-delete</v-icon>
                            </v-btn>
                          </div>
                        </div>
                        <div v-if="formData.sampleDateType === 'period'">
                          <div v-for="(period, idx) in formData.samplePeriods" :key="'sample-period-' + idx"
                            class="d-flex align-center mb-2 gap-2">
                            <v-row class="flex-grow-1">
                              <v-col cols="12" sm="6">
                                <v-menu v-model="menuPeriodStart[idx]" :close-on-content-click="false"
                                  transition="scale-transition" offset-y min-width="290">
                                  <template #activator="{ props }">
                                    <v-text-field v-model="formData.samplePeriods[idx].start" label="Period Start Date"
                                      prepend-inner-icon="mdi-calendar-start" readonly v-bind="props"
                                      class="mb-2"></v-text-field>
                                  </template>
                                  <v-card flat>
                                    <v-date-picker v-model="formData.samplePeriods[idx].start" weekday-format="short"
                                      landscape color="yellow-darken-3"
                                      @update:modelValue="val => { formData.samplePeriods[idx].start = formatToYMD(val); menuPeriodStart[idx] = false }" />
                                  </v-card>
                                </v-menu>
                              </v-col>
                              <v-col cols="12" sm="6">
                                <v-menu v-model="menuPeriodEnd[idx]" :close-on-content-click="false"
                                  transition="scale-transition" offset-y min-width="290">
                                  <template #activator="{ props }">
                                    <v-text-field hide-details="auto" v-model="formData.samplePeriods[idx].end" label="Period End Date"
                                      prepend-inner-icon="mdi-calendar-end" readonly v-bind="props" class="mb-2"
                                      :error="formData.samplePeriods[idx].end != '' && formData.samplePeriods[idx].start != '' && formData.samplePeriods[idx].end < formData.samplePeriods[idx].start"
                                      :error-messages="formData.samplePeriods[idx].end != '' && formData.samplePeriods[idx].start != '' && formData.samplePeriods[idx].end < formData.samplePeriods[idx].start ? ['End date must be after start date'] : []"></v-text-field>
                                  </template>
                                  <v-card flat>
                                    <v-date-picker v-model="formData.samplePeriods[idx].end" weekday-format="short"
                                      landscape color="yellow-darken-3"
                                      @update:modelValue="val => { formData.samplePeriods[idx].end = formatToYMD(val); menuPeriodEnd[idx] = false }" />
                                  </v-card>
                                </v-menu>
                              </v-col>
                            </v-row>
                            <v-btn icon color="error" variant="text" @click.stop="removeSamplePeriod(idx)"
                              v-if="formData.samplePeriods.length > 1">
                              <v-icon>mdi-delete</v-icon>
                            </v-btn>
                          </div>

                        </div>
                      </div>
                    </div>

                    <!-- Measurements -->
                    <div class="mb-6 pa-4 border-light rounded">
                      <div class="d-flex align-center mb-4">
                        <h5 class="text-body-2 mb-0 font-weight-bold">
                          <v-icon class="mr-2" size="small">mdi-ruler</v-icon>
                          Measurements
                        </h5>
                        <v-spacer></v-spacer>
                        <v-btn size="small" color="primary" prepend-icon="mdi-plus" @click="addMeasurement">
                          Add Measurement
                        </v-btn>
                      </div>

                      <div>
                        <div v-for="(measurement, index) in formData.measurements" :key="index"
                          class="mb-4 pa-4 border-light rounded">
                          <div class="d-flex justify-space-between align-center mb-3">
                            <span class="text-body-2 font-weight-bold">Measurement {{ index + 1 }}</span>
                            <v-btn v-if="formData.measurements.length >= 1" icon size="small" variant="text" color="error"
                              @click.stop="removeMeasurement(index)">
                              <v-icon>mdi-delete</v-icon>
                            </v-btn>
                          </div>

                          <v-row>
                            <v-col cols="12" sm="6">
                              <v-text-field v-model="measurement.nature" label="Nature of Measurement *"
                                prepend-inner-icon="mdi-ruler" :rules="[rules.required(), rules.safeCharacters(), rules.maxLength(100)]"
                                :maxlength="100" class="is-required"></v-text-field>
                            </v-col>
                            <v-col cols="12" sm="3">
                              <v-text-field v-model="measurement.abbreviation" label="Abbreviation *"
                                :rules="[rules.required(), rules.safeCharacters(), rules.maxLength(100)]" :maxlength="100" class="is-required"></v-text-field>
                            </v-col>
                            <v-col cols="12" sm="3">
                              <v-text-field v-model="measurement.unit" label="Unit *"
                                :rules="[rules.required(), rules.safeCharacters(), rules.maxLength(100)]" :maxlength="100" class="is-required"></v-text-field>
                            </v-col>
                          </v-row>
                        </div>
                      </div>
                    </div>

                    <!-- Sampling Points -->
                    <div class="pa-4 border-light rounded">
                      <div class="d-flex align-center mb-4">
                        <h5 class="text-body-2 mb-0 font-weight-bold">
                          <v-icon class="mr-2" size="small">mdi-map-marker</v-icon>
                          Sampling Points
                        </h5>
                        <v-spacer></v-spacer>
                        <v-btn size="small" color="primary" prepend-icon="mdi-plus" @click="addSamplingPoint">
                          Add Sampling Point
                        </v-btn>
                      </div>

                      <div v-for="(samplingPoint, index) in formData.samplingPoints" :key="index"
                        class="mb-6 pa-4 bg-light rounded">
                        <div class="d-flex justify-space-between align-center mb-4">
                          <span class="text-body-2 font-weight-bold">Sampling Point {{ index + 1 }}</span>
                          <v-btn v-if="formData.samplingPoints.length > 1" icon size="small" variant="text" color="error"
                            @click.stop="removeSamplingPoint(index)">
                            <v-icon>mdi-delete</v-icon>
                          </v-btn>
                        </div>

                        <v-row>
                          <v-col cols="12" sm="6">
                            <v-text-field v-model="samplingPoint.name" label="Name" prepend-inner-icon="mdi-text"
                              :rules="[rules.safeCharacters(), rules.maxLength(100)]" :maxlength="100" class="mb-4"></v-text-field>
                          </v-col>
                          <v-col cols="12" sm="6">
                            <v-select v-model="samplingPoint.coordinateSystem" label="Coordinate System"
                              :items="coordinateReferenceSystems" prepend-inner-icon="mdi-map-grid"
                              :rules="[rules.safeCharacters(), rules.coordinateSystem()]" class="mb-4" :readonly="true"></v-select>
                          </v-col>
                        </v-row>
                        <v-row>
                          <v-col cols="12" sm="4">
                            <v-text-field v-model="samplingPoint.abbreviation" label="Abbreviation"
                              :rules="[rules.safeCharacters(), rules.maxLength(100)]" :maxlength="100" class="mb-4"></v-text-field>
                          </v-col>
                          <v-col cols="12" sm="4">
                            <v-text-field v-model="samplingPoint.longitude" label="Longitude"
                              :rules="[rules.safeCharacters(), rules.longitude()]" type="number"
                              class="mb-4"></v-text-field>
                          </v-col>
                          <v-col cols="12" sm="4">
                            <v-text-field v-model="samplingPoint.latitude" label="Latitude"
                              :rules="[rules.safeCharacters(), rules.latitude()]" type="number"></v-text-field>
                          </v-col>
                        </v-row>
                        <v-row>
                          <v-col cols="12" sm="6">
                            <v-text-field v-model="samplingPoint.elevation" label="Elevation (m)" type="number"
                              :rules="[rules.safeCharacters(), rules.maxLength(100)]" :maxlength="100" class="mb-4"></v-text-field>
                          </v-col>
                          <v-col cols="12" sm="6">
                            <v-text-field v-model="samplingPoint.description" label="Description"
                              :rules="[rules.safeCharacters(), rules.maxLength(100)]" :maxlength="100" class="mb-4"></v-text-field>
                          </v-col>
                        </v-row>
                      </div>
                    </div>
                  </div>
                </v-expansion-panel-text>
              </v-expansion-panel>

              <!-- METHODOLOGY PANEL -->
              <v-expansion-panel>
                <v-expansion-panel-title>
                  <v-icon class="mr-2" color="orange-darken-4">mdi-pencil</v-icon>
                  <span class="text-subtitle-1 font-weight-bold">Methodology</span>
                  <span v-if="isPanelMarkedMissing('Methodology')" class="panel-missing-indicator">->missing
                    field(s)</span>
                  <v-spacer></v-spacer>
                  <div class="completion-bar-container ml-2">
                  </div>
                </v-expansion-panel-title>
                <v-expansion-panel-text>
                  <div class="mb-4">
                    <!-- Procedure Section -->
                    <div class="mb-6 pa-4 border-light rounded">
                      <h5 class="text-body-2 mb-4 font-weight-bold">
                        <v-icon class="mr-2" size="small">mdi-tag</v-icon>
                        Procedure
                        <v-btn size="small" icon variant="text" @click="methodoDialog = true" title="What is IGSN?">
                          <v-icon size="small">mdi-help-circle</v-icon>
                        </v-btn>
                      </h5>

                      <div class="d-flex align-center justify-space-between mb-4">
                        <span class="text-caption text-gray"></span>
                        <v-btn size="small" color="primary" prepend-icon="mdi-plus" @click="addMethodologyKeyword">
                          Add process
                        </v-btn>
                      </div>

                      <div v-for="(keyword, index) in formData.methodologyKeywords" :key="'keyword-' + index"
                        class="mb-4 pa-3 bg-light rounded">
                        <div class="d-flex justify-space-between align-center mb-3">
                          <span class="text-body-2 font-weight-bold">Process {{ index + 1 }}</span>
                          <v-btn v-if="formData.methodologyKeywords.length > 0" icon size="small" variant="text" color="error"
                            @click.stop="removeMethodologyKeyword(index)">
                            <v-icon>mdi-delete</v-icon>
                          </v-btn>
                        </div>
                        <v-row>
                          <v-col cols="12" sm="4">
                            <v-text-field v-model="keyword.keyword" label="Name" prepend-inner-icon="mdi-tag"
                              :rules="[rules.safeCharacters(), rules.maxLength(100)]" :maxlength="100" density="compact"></v-text-field>
                          </v-col>
                          <v-col cols="12" sm="8">
                            <v-text-field v-model="keyword.description" label="Description"
                              prepend-inner-icon="mdi-text" :rules="[rules.safeCharacters(), rules.maxLength(100)]"
                              :maxlength="100" density="compact"></v-text-field>
                          </v-col>
                        </v-row>
                      </div>
                    </div>

                    <!-- Acronyms Section -->
                    <div class="mb-4 pa-4 border-light rounded">
                      <h5 class="text-body-2 mb-4 font-weight-bold">
                        <v-icon class="mr-2" size="small">mdi-alphabetical-variant</v-icon>
                        Acronyms
                      </h5>

                      <div class="d-flex align-center justify-space-between mb-4">
                        <span class="text-caption text-gray"></span>
                        <v-btn size="small" color="primary" prepend-icon="mdi-plus" @click="addMethodologyAcronym">
                          Add Acronym
                        </v-btn>
                      </div>

                      <div v-for="(acronym, index) in formData.methodologyAcronyms" :key="'acronym-' + index"
                        class="mb-4 pa-3 bg-light rounded">
                        <div class="d-flex justify-space-between align-center mb-3">
                          <span class="text-body-2 font-weight-bold">Acronym {{ index + 1 }}</span>
                          <v-btn v-if="formData.methodologyAcronyms.length > 0" icon size="small" variant="text" color="error"
                            @click.stop="removeMethodologyAcronym(index)">
                            <v-icon>mdi-delete</v-icon>
                          </v-btn>
                        </div>
                        <v-row>
                          <v-col cols="12" sm="4">
                            <v-text-field v-model="acronym.acronym" label="Acronym"
                              prepend-inner-icon="mdi-alphabetical-variant" :rules="[rules.safeCharacters(), rules.maxLength(100)]"
                              :maxlength="100" density="compact"></v-text-field>
                          </v-col>
                          <v-col cols="12" sm="8">
                            <v-text-field v-model="acronym.description" label="Description"
                              prepend-inner-icon="mdi-text" :rules="[rules.safeCharacters(), rules.maxLength(100)]"
                              :maxlength="100" density="compact"></v-text-field>
                          </v-col>
                        </v-row>
                      </div>
                    </div>
                  </div>
                </v-expansion-panel-text>
              </v-expansion-panel>

              <!-- OTHER ID PANEL -->
              <v-expansion-panel>
                <v-expansion-panel-title>
                  <v-icon class="mr-2" color="orange-darken-4">mdi-link</v-icon>
                  <span class="text-subtitle-1 font-weight-bold">Other Identifiers</span>
                  <span v-if="isPanelMarkedMissing('Other Identifiers')" class="panel-missing-indicator">->missing
                    field(s)</span>
                  <v-spacer></v-spacer>
                </v-expansion-panel-title>
                <v-expansion-panel-text>
                  <div class="mb-4">
                    <div class="d-flex gap-2 mb-4 align-center">
                      <v-text-field v-model="formData.swhid" label="SWHID of Software or Algorithm"
                        prepend-inner-icon="mdi-code-braces" :rules="[rules.swhid()]"
                        class="flex-grow-1"></v-text-field>
                      <v-btn size="small" icon variant="text" @click="showAbbreviationExplain('SWHID')"
                        title="What is SWHID?" class="mb-6">
                        <v-icon size="small">mdi-help-circle</v-icon>
                      </v-btn>
                    </div>
                    <div class="d-flex gap-2 mb-4 align-center">
                      <v-text-field v-model="formData.pidinst" label="PIDINST of Analysis Instruments"
                        prepend-inner-icon="mdi-tools" :rules="[rules.pidinst()]" class="flex-grow-1"></v-text-field>
                      <v-btn size="small" icon variant="text" @click="showAbbreviationExplain('PIDINST')"
                        title="What is PIDINST?" class="mb-6">
                        <v-icon size="small">mdi-help-circle</v-icon>
                      </v-btn>
                    </div>
                    <div class="d-flex gap-2 mb-4 align-center">
                      <v-text-field v-model="formData.RAiD" label="RAiD of research activities"
                        prepend-inner-icon="mdi-eyedropper" :rules="[rules.RAiD()]" class="flex-grow-1"></v-text-field>
                      <v-btn size="small" icon variant="text" @click="showAbbreviationExplain('RAiD')"
                        title="What is RAiD?" class="mb-6">
                        <v-icon size="small">mdi-help-circle</v-icon>
                      </v-btn>
                    </div>

                  </div>
                </v-expansion-panel-text>
              </v-expansion-panel>

              <!-- LICENSE & ACCESS CONTROL PANEL -->
              <v-expansion-panel>
                <v-expansion-panel-title>
                  <v-icon class="mr-2" color="yellow-darken-3">mdi-lock</v-icon>
                  <span class="text-subtitle-1 font-weight-bold">License & Access Control</span>
                  <span v-if="isPanelMarkedMissing('License & Access Control')"
                    class="panel-missing-indicator">->missing
                    field(s)</span>
                  <v-spacer></v-spacer>
                  <div class="completion-bar-container ml-2">
                    <v-progress-linear color="yellow-darken-3" striped :model-value="licenseAccessPercentage"
                      :value="licenseAccessPercentage" height="24" class="completion-bar">
                      <template #default="{ value }">
                        <span class="completion-text">{{ value }}%</span>
                      </template>
                    </v-progress-linear>
                  </div>
                </v-expansion-panel-title>
                <v-expansion-panel-text>
                  <div class="mb-4">
                    <v-select v-model="formData.license" label="License *" :items="licenses"
                      prepend-inner-icon="mdi-file-document" :rules="[rules.required()]"
                      class="mb-4 is-required"></v-select>

                    <v-select v-model="formData.accessType" label="Access Type *" :items="accessTypes"
                      prepend-inner-icon="mdi-lock" :rules="[rules.required()]" class="mb-4 is-required"></v-select>

                    <v-menu v-model="menuEmbargo" :close-on-content-click="false" transition="scale-transition" offset-y
                      min-width="290">
                      <template #activator="{ props }">
                        <v-text-field v-if="formData.accessType === 'Embargo'" v-model="formData.embargoDate"
                          label="Embargo Until *" prepend-inner-icon="mdi-calendar" readonly v-bind="props"
                          :rules="[rules.required()]" class="mb-4 is-required"></v-text-field>
                      </template>
                      <v-card flat>
                        <v-date-picker v-model="formData.embargoDate" weekday-format="short" landscape
                          color="yellow-darken-3"
                          @update:modelValue="val => { formData.embargoDate = formatToYMD(val); menuEmbargo = false }" />
                      </v-card>

                    </v-menu>
                  </div>
                </v-expansion-panel-text>
              </v-expansion-panel>

              <!-- Additional Fields -->
              <v-expansion-panel>
                <v-expansion-panel-title>
                  <v-icon class="mr-2" color="turquoise">mdi-plus-circle</v-icon>
                  <span class="text-subtitle-1 font-weight-bold">Additional Fields</span>
                  <span v-if="isPanelMarkedMissing('Additional Fields')" class="panel-missing-indicator">->missing
                    field(s)</span>
                </v-expansion-panel-title>
                <v-expansion-panel-text>
                  <v-btn color="primary" prepend-icon="mdi-plus" @click="addAdditionalField" class="mb-4">
                    Add Field
                  </v-btn>
                  <v-btn size="small" icon variant="text" @click="addFieldDialog = true" title="What is an additional field?" class="mb-4">
                    <v-icon size="small">mdi-help-circle</v-icon>
                  </v-btn>
                  <div v-for="(field, index) in formData.additionalFields" :key="index" class="mb-4">
                    <v-row>
                      <v-col cols="12" sm="5">
                        <v-text-field v-model="field.name" label="Field Name" prepend-inner-icon="mdi-label"
                          :rules="[rules.safeCharacters(), rules.maxLength(100)]" :maxlength="100"></v-text-field>
                      </v-col>
                      <v-col cols="12" sm="6">
                        <v-text-field v-model="field.value" label="Field Value"
                          :rules="[rules.safeCharacters(), rules.maxLength(100)]" :maxlength="100"></v-text-field>
                      </v-col>
                      <v-col cols="12" sm="1" class="d-flex align-center">
                        <v-btn icon size="small" color="error" variant="text" @click.stop="removeAdditionalField(index)">
                          <v-icon>mdi-delete</v-icon>
                        </v-btn>
                      </v-col>
                    </v-row>
                  </div>
                </v-expansion-panel-text>
              </v-expansion-panel>

              <!-- DATASET FILE PANEL -->
              <v-expansion-panel>
                <v-expansion-panel-title>
                  <v-icon class="mr-2" color="turquoise">mdi-file-upload</v-icon>
                  <span class="text-subtitle-1 font-weight-bold">Dataset File</span>
                  <span v-if="isPanelMarkedMissing('Dataset File')" class="panel-missing-indicator">->missing
                    field(s)</span>
                  <v-spacer></v-spacer>
                  <div class="ml-2">
                    <v-chip
                      :color="(formData.datasetFileOld || []).filter(f => !f._deleted).length > 0 || (confirmedFiles && confirmedFiles.length > 0) ? 'success' : 'error'"
                      size="small">
                      {{((formData.datasetFileOld || []).filter(f => !f._deleted).length > 0) || (confirmedFiles &&
                        confirmedFiles.length > 0) ? 'File(s) selected' : 'File missing' }}
                    </v-chip>
                  </div>
                </v-expansion-panel-title>
                <v-expansion-panel-text>
                  <div class="py-4">
                    <div class="file-dropzone mb-4" :class="{ 'file-dropzone--active': isModifyDropzoneDragging }"
                      role="button" tabindex="0" @click="openModifyFileDialog"
                      @keydown.enter.prevent="openModifyFileDialog" @keydown.space.prevent="openModifyFileDialog"
                      @dragenter.prevent="isModifyDropzoneDragging = true"
                      @dragover.prevent="isModifyDropzoneDragging = true"
                      @dragleave.prevent="isModifyDropzoneDragging = false" @drop.prevent="onModifyDrop">
                      <v-icon size="32" color="primary" class="mb-2">mdi-tray-arrow-down</v-icon>
                      <div class="text-body-1 font-weight-medium">Drag and drop files here</div>
                      <div class="text-caption text-medium-emphasis">or click this area to browse files</div>
                      <input ref="modifyFileInputRef" type="file" multiple class="d-none"
                        @change="onModifyFileInputChange" />
                    </div>
                    <v-alert v-if="fileInputValidationMessage" dense text type="error" class="mb-3">
                      {{ fileInputValidationMessage }}
                    </v-alert>
                    <div v-if="displayedFiles.length > 0">
                      <div v-for="(file, idx) in displayedFiles"
                        :key="file._key || file.name + file.size + file.lastModified" class="mb-2 d-flex align-center">
                        <v-icon color="primary" class="mr-1">mdi-file-document</v-icon>
                        <span v-if="file.url">
                          <a href="#" @click.prevent="downloadFile(file)" class="mr-2">{{ file.name }}</a>
                        </span>
                        <span v-else class="mr-2">{{ file.name }}</span>
                        <v-btn icon color="error" size="small" variant="text" 
                          @click.stop="file.url ? removeOldFile(file) : removeNewFile(idx)">
                          <v-icon>mdi-delete</v-icon>
                        </v-btn>
                        <v-chip v-if="!file.url" color="primary" size="x-small" class="ml-2">New</v-chip>
                        <div v-if="fileDuplicateMessages[file.name] || fileDuplicateMessages['__generic__']"
                          class="ml-4 d-flex align-center">
                          <v-alert dense text type="error" class="flex-grow-1">{{ fileDuplicateMessages[file.name] ||
                            fileDuplicateMessages['__generic__'] }}</v-alert>
                          <v-btn text small color="primary" class="ml-2" v-if="fileDuplicateDatasetMap[file.name]"
                            @click.prevent="openDatasetInNewTab(fileDuplicateDatasetMap[file.name])">View
                            dataset</v-btn>
                        </div>
                      </div>
                    </div>
                    <div v-else>
                      <v-alert type="info">No file available.</v-alert>
                    </div>
                    <v-alert type="info" icon="mdi-information" class="mt-4">
                      Supported formats for visualisation: PDF, images (JGP, JPEG, PNG, ect), TXT, Excel tables (XLS,
                      XLSX, ect) with
                      max size 9GB.
                    </v-alert>
                  </div>
                </v-expansion-panel-text>
              </v-expansion-panel>
            </v-expansion-panels>

            <div class="mt-8 mb-4">
              <v-row>
                <v-col cols="12" sm="6">
                  <v-btn color="primary" size="large" :loading="(verifyingSubmission || submitting) && !showUploadProgress('submit')"
                    type="submit" prepend-icon="mdi-send" class="w-100 upload-btn">
                    <span v-if="showUploadProgress('submit')">
                      {{ uploadProgress >= 100 ? 'Processing…' : `Uploading… ${uploadProgress}%` }}
                    </span>
                    <span v-else>Submit Dataset</span>
                    <v-progress-linear v-if="showUploadProgress('submit')" :model-value="uploadProgress"
                      absolute location="bottom" color="white" height="4" />
                  </v-btn>
                </v-col>
                <v-col cols="12" sm="6" v-if="formData.draft || file_workflow === 'addData'">
                  <v-btn color="primary" size="large" :loading="draftSubmitting && !showUploadProgress('draft')"
                    @click="saveDraftWrapper" prepend-icon="mdi-content-save" class="w-100 upload-btn" variant="tonal">
                    <span v-if="showUploadProgress('draft')">
                      {{ uploadProgress >= 100 ? 'Processing…' : `Uploading… ${uploadProgress}%` }}
                    </span>
                    <span v-else>Save draft</span>
                    <v-progress-linear v-if="showUploadProgress('draft')" :model-value="uploadProgress"
                      absolute location="bottom" height="4" />
                  </v-btn>
                </v-col>
                <v-col cols="12" sm="12">
                  <v-btn color="secondary" size="large" variant="outlined" @click="showResetDialog = true"
                    prepend-icon="mdi-refresh" class="w-100">
                    Reset Form
                  </v-btn>
                </v-col>
              </v-row>
            </div>

            <!-- Reset Confirmation Dialog -->
            <v-dialog v-model="showResetDialog" max-width="400" persistent>
              <v-card>
                <v-card-title class="d-flex justify-center">
                  <v-icon class="mr-2" color="warning">mdi-alert</v-icon>
                  Confirm Form Reset
                </v-card-title>
                <v-divider></v-divider>
                <v-card-text class="pt-4">
                  Are you sure you want to reset the form? This will clear all fields and cannot be undone.
                </v-card-text>
                <v-divider></v-divider>
                <v-card-actions class="pa-4">
                  <v-spacer></v-spacer>
                  <v-btn color="secondary" @click="showResetDialog = false">
                    Cancel
                  </v-btn>
                  <v-btn color="error" @click="confirmReset">
                    Reset
                  </v-btn>
                </v-card-actions>
              </v-card>
            </v-dialog>

            <!-- Abbreviation Help Dialog -->
            <v-dialog v-model="showAbbreviationHelp" max-width="700">
              <v-card>
                <v-card-title class="d-flex justify-center">
                  <v-icon class="mr-2" color="primary">mdi-information</v-icon>
                  {{ abbreviationToExplain.label }}
                </v-card-title>
                <v-divider></v-divider>
                <v-card-text class="pt-4">
                  <div class="mb-4">
                    <p class="font-weight-bold mb-2">Abbreviation: {{ abbreviationToExplain.abbreviation }}</p>
                    <p class="mb-2">{{ abbreviationToExplain.explanation }}</p>
                    <p v-if="abbreviationToExplain.example" class="text-caption text-gray">
                      <strong>Example:</strong> {{ abbreviationToExplain.example }}
                    </p>
                  </div>
                </v-card-text>
                <v-divider></v-divider>
                <v-card-actions class="pa-4">
                  <v-spacer></v-spacer>
                  <v-btn variant="text" @click="showAbbreviationHelp = false">
                    Close
                  </v-btn>
                </v-card-actions>
              </v-card>
            </v-dialog>

            <!-- Concept Help Dialog -->
            <v-dialog v-model="showConceptHelpObject" max-width="700">
              <v-card>
                <v-card-title class="d-flex justify-center">
                  <v-icon class="mr-2" color="primary">mdi-information</v-icon>
                  {{ conceptToExplain.label }}
                </v-card-title>
                <v-divider></v-divider>
                <v-card-text class="pt-4">
                  <div class="mb-4">
                    <p class="mb-2">{{ conceptToExplain.explanation }}</p>
                    <p class="mb-2 text-orange">{{ conceptToExplain.tips }}</p>
                  </div>
                </v-card-text>
                <v-divider></v-divider>
                <v-card-actions class="pa-4">
                  <v-spacer></v-spacer>
                  <v-btn variant="text" @click="showConceptHelpObject = false">
                    Close
                  </v-btn>
                </v-card-actions>
              </v-card>
            </v-dialog>

            <!-- Methodology keywords dialog-->
            <v-dialog v-model="methodoDialog" max-width="700">
              <v-card>
                <v-card-title class="d-flex justify-center">
                  <v-icon class="mr-2" color="primary">mdi-information</v-icon>
                  Methodology keywords exemples
                </v-card-title>
                <v-divider></v-divider>
                <v-card-text class="pt-4">
                  <div class="mb-4">
                    <p class="mb-2">In this section you can talk about some process you used. Here are some exemples :
                    </p>
                    <v-list>
                      <v-list-item prepend-icon="mdi-arrow-right-thin" title="sampling method"></v-list-item>
                      <v-list-item prepend-icon="mdi-arrow-right-thin" title="conditioning"></v-list-item>
                      <v-list-item prepend-icon="mdi-arrow-right-thin" title="analysis methods"></v-list-item>
                      <v-list-item prepend-icon="mdi-arrow-right-thin" title="field campaign report"></v-list-item>
                      <v-list-item prepend-icon="mdi-arrow-right-thin" title="sample storage"></v-list-item>
                      <v-list-item prepend-icon="mdi-arrow-right-thin" title="other comment"></v-list-item>
                    </v-list>
                  </div>
                </v-card-text>
                <v-divider></v-divider>
                <v-card-actions class="pa-4">
                  <v-spacer></v-spacer>
                  <v-btn variant="text" @click="methodoDialog = false">
                    Close
                  </v-btn>
                </v-card-actions>
              </v-card>
            </v-dialog>

            <!-- Additional Fields dialog-->
            <v-dialog v-model="addFieldDialog" max-width="700">
              <v-card>
                <v-card-title class="d-flex justify-center">
                  <v-icon class="mr-2" color="primary">mdi-information</v-icon>
                  Additional fields exemples
                </v-card-title>
                <v-divider></v-divider>
                <v-card-text class="pt-4">
                  <div class="mb-4">
                    <p class="mb-2">In this section you can talk about some information that did not fit elsewhere in the form. Here are some examples:
                    </p>
                    <v-list>
                      <v-list-item prepend-icon="mdi-arrow-right-thin" title="Other people that participated in the data collection"></v-list-item>
                      <v-list-item prepend-icon="mdi-arrow-right-thin" title="Related datasets"></v-list-item>
                      <v-list-item prepend-icon="mdi-arrow-right-thin" title="Other identifiers"></v-list-item>
                    </v-list>
                  </div>
                </v-card-text>
                <v-divider></v-divider>
                <v-card-actions class="pa-4">
                  <v-spacer></v-spacer>
                  <v-btn variant="text" @click="addFieldDialog = false">
                    Close
                  </v-btn>
                </v-card-actions>
              </v-card>
            </v-dialog>

            <!-- Keyword Confirmation Dialog -->
            <v-dialog v-model="keywordConfirmDialog" max-width="600" persistent>
              <v-card>
                <v-card-title class="d-flex justify-center">
                  <v-icon class="mr-2" color="warning">mdi-alert</v-icon>
                  Keywords outside EarthPortal
                </v-card-title>
                <v-divider></v-divider>
                <v-card-text class="pt-4">
                  <p class="mb-3">
                    The following keywords do not correspond to any known term in EarthPortal
                    (nor to a similar keyword already used). Confirm each one to keep it as is, or edit it.
                  </p>
                  <v-list>
                    <v-list-item v-for="index in keywordConfirmIndexes" :key="index" class="mb-2">
                      <div class="d-flex flex-column w-100">
                        <div v-if="keywordEditDrafts[index] !== undefined" class="d-flex align-center justify-space-between w-100 gap-2">
                          <v-combobox
                            :model-value="keywordEditDrafts[index]"
                            :items="keywordMenuOpenIndex === index ? keywordAutocompleteItems : []"
                            label="Edit keyword"
                            density="compact"
                            hide-details="auto"
                            class="flex-grow-1"
                            no-filter
                            clearable
                            :hide-no-data="false"
                            :no-data-text="keywordAutocompleteNoDataText"
                            :loading="keywordAutocompleteLoading"
                            @update:modelValue="updateKeywordDraft(index, $event)"
                            @focus="onKeywordInputFocus(index)"
                            @click:control="onKeywordInputFocus(index)"
                            @update:search="onKeywordTyped(index, $event)"
                            @update:menu="onKeywordMenuUpdate"
                            @blur="onKeywordBlur(index)"
                            @keyup.enter="applyEditedKeyword(index)"
                          />
                          <div class="d-flex align-center">
                            <v-btn size="small" variant="text" @click="cancelKeywordEdit(index)">Cancel</v-btn>
                            <v-btn size="small" color="primary" @click="applyEditedKeyword(index)">Apply</v-btn>
                          </div>
                        </div>
                        <div v-else class="d-flex align-center justify-space-between w-100">
                          <span>« <strong>{{ formData.keywords[index] }}</strong> »</span>
                          <div>
                            <v-btn size="small" variant="text" @click="startKeywordEdit(index)">Edit</v-btn>
                            <v-btn size="small" color="primary" @click="confirmKeywordAt(index)">Confirm</v-btn>
                          </div>
                        </div>
                      </div>
                    </v-list-item>
                  </v-list>
                </v-card-text>
                <v-divider></v-divider>
                <v-card-actions class="pa-4">
                  <v-spacer></v-spacer>
                  <v-btn variant="text" @click="closeKeywordConfirmDialog">Cancel</v-btn>
                  <v-btn color="primary" v-if="keywordConfirmIndexes.length > 0"
                    @click="confirmAllPendingKeywords">Confirm all</v-btn>
                </v-card-actions>
              </v-card>
            </v-dialog>

            <!-- Keyword Suggestions Dialog -->
            <v-dialog v-model="showKeywordSuggestions" max-width="700">
              <v-card>
                <v-card-title class="d-flex justify-center">
                  <v-icon class="mr-2" color="primary">mdi-information</v-icon>
                  Keyword Suggestions
                </v-card-title>
                <v-divider></v-divider>
                <v-card-text class="pt-4">
                  <div class="mb-4" v-if="generatedKeywords.length > 0">
                    <p class="mb-2">Choose any of the following suggestions:</p>
                    <ul class="pl-4">
                      <v-list-item v-for="(suggestion, index) in generatedKeywords" :key="index" class="mb-2" prepend-icon="mdi-circle-small" @click="selectKeywordSuggestion(suggestion)">
                        {{ suggestion }}
                      </v-list-item>
                    </ul>
                  </div>
                  <div v-else>
                    <p>No suggestions available.</p>
                    <i>Try to add more text in title, subtitle or description.</i>
                  </div>
                </v-card-text>
                <v-divider></v-divider>
                <v-card-actions class="pa-4">
                  <v-spacer></v-spacer>
                  <v-btn variant="text" @click="showKeywordSuggestions = false">Close</v-btn>
                </v-card-actions>
              </v-card>
            </v-dialog>

            <!-- Missing Fields Dialog -->
            <v-dialog v-model="showMissingFieldsDialog" max-width="700">
              <v-card>
                <v-card-title class="d-flex justify-center">
                  <v-icon class="mr-2" color="warning">mdi-alert-circle</v-icon>
                  {{ validationDialogTitle }}
                </v-card-title>
                <v-divider></v-divider>
                <v-card-text class="pt-4">
                  <div class="mb-4">
                    <p class="text-body-2 mb-4">{{ validationDialogMessage }}</p>
                    <ul class="pl-4">
                      <!-- Each entry is precomputed in JS as { icon, iconColor, displayText }. -->
                      <li v-for="(field, index) in missingFields" :key="index" class="mb-2">
                        <!-- Icon and color mirror the icon shown in the corresponding panel title. -->
                        <v-icon size="small" class="mr-1" :color="field.iconColor || 'warning'">{{ field.icon
                          }}</v-icon>
                        <span class="mr-1">&gt;</span>
                        <!-- Human-readable line like: Methodology - Procedure: Description -->
                        {{ field.displayText }}
                      </li>
                    </ul>
                  </div>
                </v-card-text>
                <v-divider></v-divider>
                <v-card-actions class="pa-4">
                  <v-spacer></v-spacer>
                  <v-btn variant="text" @click="showMissingFieldsDialog = false">
                    Close
                  </v-btn>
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
                  <v-text-field v-model="requestedScientificDomain" label="Scientific domain name"
                    prepend-inner-icon="mdi-flask" :rules="[rules.required(), rules.safeCharacters(), rules.maxLength(100)]"
                    :maxlength="100" hide-details="auto"></v-text-field>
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
                  <captcha-widget ref="captchaWidget" class="mt-2" v-model="altchaPayload"></captcha-widget>
                </v-card-text>
                <v-divider></v-divider>
                <v-card-actions>
                  <v-spacer></v-spacer>
                  <v-btn variant="text" @click="showEntityDialog=false">Cancel</v-btn>
                  <v-btn color="primary" @click="submitEntityRequest">Send request</v-btn>
                </v-card-actions>
              </v-card>
            </v-dialog>
          </v-form>
        </div>
      </v-col>
    </v-row>

    <!-- Metadata Help Dialog -->
    <MetadataHelpDialog v-model="showMetadataHelpDialog" :results="metadataHelpResults" :loading="metadataHelpLoading"
      :user-results="userMetadataResults" :user-loading="userMetadataLoading" :query="metadataHelpQuery"
      @dataset-selected="handleDatasetSelectedWrapper" @template-file-selected="handleTemplateFileSelected" />

    <!-- Data Merge Confirmation Dialog -->
    <DataMergeConfirmDialog v-model="showMergeConfirmDialog" :conflicts="mergeConflicts"
      @confirm="onMergeConfirm($event)"
      @cancel="handleMergeCancel(() => { showMergeConfirmDialog = false; pendingDataset = null })" />

    <!-- File duplicate dialog -->
    <v-dialog v-model="fileDuplicateDialog" max-width="700">
      <v-card>
        <v-card-title class="d-flex justify-center">
          <v-icon class="mr-2">mdi-alert</v-icon>
          File Name Conflicts
        </v-card-title>
        <v-divider></v-divider>
        <v-card-text>
          <p>Are you sure you want to submit these files with conflicting names?</p>
          <ul class="pl-4">
            <li v-for="(message, filename) in fileDuplicateMessages" :key="filename" class="mb-2">
              {{ filename }}
            </li>
          </ul>
        </v-card-text>
        <v-divider></v-divider>
        <v-card-actions>
          <v-spacer></v-spacer>
          <v-btn variant="text" @click="fileDuplicateDialog = false">Close</v-btn>
          <v-btn color="primary" @click="fileDuplicatesConfirmed = true; confirmedFileCheckKey = checkedFileConfirmationKey; fileDuplicateDialog = false; submitDataset()">Confirm</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>
  </v-container>
</template>

<script>
import { useRouter } from 'vue-router'
import { useSnackbarStore } from '@/stores/snackbar'
import { useAuthStore } from '@/stores/authStore'
import { useInstitutionStore } from '@/stores/institutionStore'
import api from '@/client/api'
import { rules } from '@/utils/final'
import { languages, licenses, accessTypes, coordinateReferenceSystems, abbreviations, contributorType } from '@/utils/datasetLists'
import MetadataHelpDialog from '@/components/MetadataHelpDialog.vue'
import DataMergeConfirmDialog from '@/components/DataMergeConfirmDialog.vue'
import { useDatasetFormFunctions } from '@/composables/useDatasetFormFunctions'
import { normalizeCitationDoiList } from '@/utils/metadataTemplate'
import InstitutionTreeSelect from '@/components/InstitutionTreeSelect.vue'
import CaptchaWidget from '@/components/CaptchaWidget.vue'

export default {
  name: 'DatasetForm',
  components: { MetadataHelpDialog, DataMergeConfirmDialog, InstitutionTreeSelect, CaptchaWidget },
  props: {
    formData: { type: Object, default: () => ({}) },
    file_workflow: { type: String, default: 'addData' },
    oldDatasetValues: { type: Object, default: null }
  },
  emits: ['update:formData'],

  data() {
    return {
      uploadProgress: 0,
      uploadTarget: null, // 'submit' | 'draft' | null
      allowedFileExtensions: ['zip', 'tar', 'pdf', 'csv', 'txt', 'json', 'xml', 'xlsx', 'xls', 'docx', 'doc', 'pptx', 'ppt', 'png', 'jpg', 'jpeg'],
      allowedMimeTypes: [
        'application/zip', 'application/x-tar', 'application/pdf', 'text/csv', 'text/plain',
        'application/json', 'application/xml',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/msword',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'image/png', 'image/jpeg'
      ],
      keywordSuggestions: {},
      keywordConfirmDialog: false,
      keywordConfirmIndexes: [],
      keywordEditDrafts: {},
      keywordCheckResults: {},
      keywordCheckRequests: {},
      generatedKeywords: [],
      showKeywordSuggestions: false,
      rules,
      languages,
      scientificDomains: [],
      contributorType,
      licenses,
      accessTypes,
      coordinateReferenceSystems,
      institutionsTree: [],
      fundersTree: [],
      publisherTree: [],
      form: null,
      loading: false,
      menuSampleDate: false,
      menuPeriodStart: [false],
      menuPeriodEnd: [false],
      menuEmbargo: false,
      // control expansion panels and close when clicking outside
      expansionPanelsRef: null,
      openPanel: null, // null = all closed; number for single panel index
      submitting: false,
      verifyingSubmission: false,
      draftSubmitting: false,
      showResetDialog: false,
      showAbbreviationHelp: false,
      showConceptHelp: false,
      showMissingFieldsDialog: false,
      methodoDialog: false,
      addFieldDialog: false,
      missingFields: [],
      validationDialogTitle: 'Form Validation Issues',
      validationDialogMessage: 'Please correct the following fields before submitting:',

      lastDatasetResponse: null, // Store the response from dataset submission
      duplicateDatasetId: null, // Store dataset ID from duplicate error message

      // Duplicate-checking state (inline validation)
      titleDuplicateMessage: '',
      titleChecking: false,
      titleDuplicateDataset: null, // store dataset object found for title
      fileDuplicateMessages: {}, // map filename -> message
      fileDuplicateDatasetMap: {}, // map filename -> dataset object
      fileInputValidationMessage: '',
      fileChecking: false,
      fileDuplicateDialog: false,
      fileDuplicatesConfirmed: false,
      titleCheckSequence: 0,
      fileCheckSequence: 0,
      confirmedFileCheckKey: null,
      checkedFileConfirmationKey: null,

      abbreviationToExplain: {
        label: '',
        abbreviation: '',
        explanation: '',
        example: ''
      },
      conceptToExplain: {
        label: '',
        explanation: '',
      },

      // Metadata help dialog state
      showMetadataHelpDialog: false,
      metadataHelpResults: [],
      metadataHelpLoading: false,
      metadataHelpQuery: '',
      userMetadataResults: [],
      userMetadataLoading: false,

      // Data merge dialog state
      showMergeConfirmDialog: false,
      mergeConflicts: [],
      pendingDataset: null,

      addFileInputRef: null,
      modifyFileInputRef: null,
      addFileInputModel: [],
      modifyFileInputModel: [],
      isAddDropzoneDragging: false,
      isModifyDropzoneDragging: false,
      showScientificDomainDialog: false,
      showEntityDialog: false,
      requestedScientificDomain: '',
      requestedEntity: '',
      altchaPayload: null,

      authorAutocompleteState: {},
      authorAutocompleteCounter: 0,

      keywordAutocompleteItems: [],
      keywordAutocompleteLoading: false,
      keywordMenuOpenIndex: null,
      keywordAutocompleteLastContextKey: '',

      _df: null,
      _checkTitleTimer: null,
      _checkFilesTimer: null,
      _draftAutosaveTimer: null,
      hasDraftCreated: false,
      hasUserInteracted: false,
      isCreatingAutoDraft: false,
    }
  },

  computed: {
    keywordCheckErrors() {
      const errors = {}
      const results = this.keywordCheckResults || {}
      Object.keys(results).forEach(idx => {
        const result = results[idx]
        if (result && result.needsConfirmation && !result.confirmed) {
          errors[idx] = `This keyword does not match any known EarthPortal keyword.`
        }
      })
      return errors
    },
    displayedFiles() {
      const oldFiles = (this.formData?.datasetFileOld || []).filter(f => f && !f._deleted)
      const newFilesRaw = Array.isArray(this.formData?._confirmedFiles)
        ? this.formData._confirmedFiles
        : (this.formData?.datasetFile || [])
      const newFiles = newFilesRaw.filter(f => f && f.name).map((f, i) => ({ ...f, _key: 'new-' + i }))
      const result = [...oldFiles, ...newFiles]
      if (newFilesRaw.length !== newFiles.length) {
        console.log('[displayedFiles] WARNING: newFilesRaw has nameless entries!', { raw: newFilesRaw, filtered: newFiles })
      }
      return result
    },
    confirmedFiles() {
      const fd = this.formData || {}
      if (Array.isArray(fd._confirmedFiles) && fd._confirmedFiles.length > 0) return fd._confirmedFiles
      if (Array.isArray(fd.datasetFile) && fd.datasetFile.length > 0) return fd.datasetFile
      return []
    },
    generalInfoPercentage() {
      const fd = this.formData || {}
      let total = 4
      let filled = 0
      if (fd.title?.trim()) filled++
      if (fd.language) filled++
      if (fd.description?.trim()) filled++
        ; (fd.scientificDomains || []).forEach(scientificDomain => {
          if (this.hasScientificDomainValue(scientificDomain)) filled++
        })
      total += Math.max(((fd.scientificDomains || []).length - 1), 0)
      return total > 0 ? Math.round((filled / total) * 100) : 0
    },
    institutionalInfoPercentage() {
      return this.formData?.publisher ? 100 : 0
    },
    authorsPercentage() {
      if (!this.formData?.authors || this.formData.authors.length === 0) return 0
      let total = 0
      let filled = 0
      this.formData.authors.forEach(author => {
        total += 4
        if (author.firstname?.trim()) filled++
        if (author.lastname?.trim()) filled++
        if (author.email?.trim()) filled++
        if (author.institution) filled++
      })
      this.formData.contributors.forEach(contributor => {
        total += 3
        if (contributor.firstname?.trim()) filled++
        if (contributor.lastname?.trim()) filled++
        if (contributor.type) filled++
      })
      return total === 0 ? 0 : Math.round((filled / total) * 100)
    },
    hasSampleInformation() {
      const fd = this.formData || {}
      const hasSampleType = Array.isArray(fd.sampleType) && fd.sampleType.some(s => s && s.trim())
      const hasSampleDate = fd.sampleDateType === 'date' ? !!fd.sampleDate : !!fd.samplePeriodStart || !!fd.samplePeriodEnd
      const hasMeasurements = (fd.measurements || []).some(measurement => measurement.nature?.trim() || measurement.abbreviation?.trim() || measurement.unit?.trim())
      const hasNoMeasurement = !!fd.noMeasurement
      return hasSampleType || hasSampleDate || hasMeasurements || hasNoMeasurement
    },
    licenseAccessPercentage() {
      const fd = this.formData || {}
      let total = 2
      let filled = 0
      if (fd.accessType === 'Embargo') total++
      if (fd.embargoDate) filled++
      if (fd.license) filled++
      if (fd.accessType) filled++
      return Math.round((filled / total) * 100)
    },
    showConceptHelpObject: {
      get() { return this.showConceptHelp },
      set(value) { this.showConceptHelp = value }
    },
    keywordAutocompleteNoDataText() {
      const text = this.buildKeywordAutocompleteText()
      if (!text) {
        return 'Fill title, subtitle or description to get keyword suggestions'
      }
      return this.keywordAutocompleteLoading
        ? 'Loading keyword suggestions...'
        : 'No keyword suggestions found'
    }
  },

  watch: {
    'formData.title'(v) {
      this.checkTitleOnServer(v)
    },
    'formData.datasetFile': {
      handler() { this.checkFilesOnServer() },
      deep: true
    },
    'formData._confirmedFiles': {
      handler() { this.checkFilesOnServer() },
      deep: true
    },
    'formData.datasetFileOld': {
      handler() { this.checkFilesOnServer() },
      deep: true
    },
    formData: {
      handler() {
        // Start or reset a timer to call handleFirstFieldChange every 5 seconds after a field is edited
        if (!this._lastFormDataSnapshot) {
          this._lastFormDataSnapshot = JSON.stringify(this.formData);
        }
        this._formDataChanged = true;
        if (this._autoDraftInterval) return;
        this.handleFirstFieldChange(); // Call immediately on first edit
        this._autoDraftInterval = setInterval(() => {
          // Only run if formData changed since last run
          const currentSnapshot = JSON.stringify(this.formData);
          if (currentSnapshot !== this._lastFormDataSnapshot) {
            this.handleFirstFieldChange();
            this._lastFormDataSnapshot = currentSnapshot;
          }
        }, 5000);
      },
      deep: true
    },
    beforeUnmount() {
      if (this._autoDraftInterval) {
        clearInterval(this._autoDraftInterval);
        this._autoDraftInterval = null;
      }
    },
    'formData.embargoDate'(v) {
      const f = this.formatToYMD(v)
      if (f !== v) this.formData.embargoDate = f
    },
    'formData.keywords': {
      handler() {
        this.checkAllKeywordsOnLoad()
      },
      deep: true
    }
  },

  created() {
    this._df = useDatasetFormFunctions()
    this.router = useRouter()
    this.snackbar = useSnackbarStore()
    this.authStore = useAuthStore()
    this.institutionStore = useInstitutionStore()
    this.ensureFormDefaults(this.formData)
    this.normalizeInstitutions(this.formData).catch(e => console.error('normalizeInstitutions failed', e))
  },

  methods: {
    hasContributorValue(value) {
      if (Array.isArray(value)) return value.some(item => this.hasContributorValue(item))
      if (value && typeof value === 'object') {
        return Object.values(value).some(item => this.hasContributorValue(item))
      }
      return value !== null && value !== undefined && String(value).trim() !== ''
    },
    isContributorFilled(contributor) {
      return Object.values(contributor || {}).some(value => this.hasContributorValue(value))
    },
    contributorFieldRequired(contributor, field) {
      return value => {
        if (!this.isContributorFilled(contributor)) return true
        return this.hasContributorValue(value) ? true : 'This field is required'
      }
    },
    showUploadProgress(target) { return this.uploadTarget === target && this.uploadProgress > 0 },
    startUpload(target) { this.uploadTarget = target; this.uploadProgress = 0 },
    endUpload() { this.uploadTarget = null; this.uploadProgress = 0 },
    getFilenameValidationMessage(name) {
      const filename = String(name || '')
      const ruleResult = this.rules.safeFileName()(filename)
      return ruleResult === true ? '' : String(ruleResult)
    },
    getExtensionValidationMessage(name, mimeType = '') {
      const filename = String(name || '')
      const match = filename.match(/\.([a-zA-Z0-9]+)$/)
      const extension = match ? match[1].toLowerCase() : ''
      const extensionOk = extension && this.allowedFileExtensions.includes(extension)

      // Browser-reported MIME type is a soft signal (some OSes report '' or generic
      // types for certain files), so only flag a MISMATCH when both are present and
      // clearly don't agree — don't hard-block on an empty/unknown mime alone.
      const mimeOk = !mimeType || this.allowedMimeTypes.includes(mimeType)

      if (!extensionOk) {
        return `File type ".${extension || 'unknown'}" is not supported for "${filename}"`
      }
      if (!mimeOk) {
        return `File "${filename}" does not match an accepted file type`
      }
      return ''
    },
    // Check all pre-existing keywords once the form is loaded (e.g. editing a
    // dataset or reloading a draft), instead of waiting for the user to type
    // or for submit. Runs the checks in parallel and is non-blocking.
    async checkAllKeywordsOnLoad() {
      const keywords = Array.isArray(this.formData?.keywords) ? this.formData.keywords : []
      this.keywordCheckResults = Object.fromEntries(
        Object.entries(this.keywordCheckResults || {}).filter(([index, result]) =>
          result?.checkedValue && result.checkedValue === String(keywords[index] || '').trim()
        )
      )
      this.formData.earthPortalKeywords = (this.formData.earthPortalKeywords || []).filter(
        keyword => keywords.some(value => String(value || '').trim() === keyword)
      )
      const checks = keywords
        .map((value, index) => ({ index, value: String(value || '').trim() }))
        .filter(({ value }) => value.length > 0)
        .map(({ index, value }) => this.fetchKeywordCheck(index, value))

      return Promise.all(checks)
    },
    // Runs the EarthPortal check for one keyword and caches the result. Never opens the dialog.
    async fetchKeywordCheck(index, value) {
      if (!this.keywordCheckResults) this.keywordCheckResults = {}
      const request = Symbol('keyword check')
      this.keywordCheckRequests[index] = request
      const isCurrent = () => this.keywordCheckRequests[index] === request &&
        String(this.formData.keywords[index] || '').trim() === value
      try {
        const resp = await api.get('/api/autocompletion/keyword-check', { params: { keyword: value, id: window.location.pathname.split('/').pop() || null } })
        if (!isCurrent()) return null
        if (typeof resp.data?.exactMatch !== 'boolean') throw new Error('Invalid keyword verification response')
        const { exactMatch, closestMatch, score, edpApproved } = resp.data || {}
        const verified = (this.formData.earthPortalKeywords || []).filter(keyword => keyword !== value)
        if (edpApproved) verified.push(value)
        this.formData.earthPortalKeywords = verified
        const isCloseEnough = !!closestMatch && score >= 0.75
        const result = {
          checkedValue: value,
          exactMatch: !!exactMatch,
          closestMatch: closestMatch || null,
          score: score || 0,
          needsConfirmation: !exactMatch && !isCloseEnough,
          confirmed: !!exactMatch || isCloseEnough ||
            (this.keywordCheckResults[index]?.checkedValue === value && this.keywordCheckResults[index]?.confirmed === true)
        }
        this.keywordCheckResults = { ...this.keywordCheckResults, [index]: result }

        if (isCloseEnough && !exactMatch) {
          this.keywordSuggestions = { ...this.keywordSuggestions, [index]: closestMatch }
        } else {
          const s = { ...this.keywordSuggestions }
          delete s[index]
          this.keywordSuggestions = s
        }
        return result
      } catch (error) {
        console.error('Keyword check failed', error)
        if (!isCurrent()) return null
        this.snackbar.trigger({ message: 'EarthPortal keyword verification failed. Previous verification status was kept.', color: 'error', icon: 'mdi-close' })
        // Fail CLOSED here: an API error should not silently let an unverified
        // keyword through — require manual confirmation instead.
        const confirmed = this.keywordCheckResults[index]?.checkedValue === value &&
          this.keywordCheckResults[index]?.confirmed === true
        const result = { checkedValue: value, exactMatch: false, closestMatch: null, score: 0, needsConfirmation: true, confirmed, failed: true }
        this.keywordCheckResults = { ...this.keywordCheckResults, [index]: result }
        return result
      }
    },
    // Blur just pre-warms the cache / updates the suggestion chip — no dialog here anymore.
    async onKeywordBlur(index) {
      const value = String(this.formData.keywords[index] || '').trim()
      if (!value) {
        const results = { ...this.keywordCheckResults }
        delete results[index]
        this.keywordCheckResults = results
        const s = { ...this.keywordSuggestions }
        delete s[index]
        this.keywordSuggestions = s
        return
      }
      await this.fetchKeywordCheck(index, value)
    },
    startKeywordEdit(index) {
      this.keywordMenuOpenIndex = index
      this.keywordEditDrafts = {
        ...this.keywordEditDrafts,
        [index]: String(this.formData.keywords[index] || '')
      }
      this.fetchKeywordAutocompleteSuggestions(false, String(this.formData.keywords[index] || ''))
    },
    cancelKeywordEdit(index) {
      const drafts = { ...this.keywordEditDrafts }
      delete drafts[index]
      this.keywordEditDrafts = drafts
      this.keywordMenuOpenIndex = null
    },
    updateKeywordDraft(index, value) {
      this.keywordEditDrafts = {
        ...this.keywordEditDrafts,
        [index]: value
      }
    },
    async applyEditedKeyword(index) {
      const value = String(this.keywordEditDrafts[index] ?? '').trim()
      const drafts = { ...this.keywordEditDrafts }
      delete drafts[index]
      this.keywordEditDrafts = drafts

      if (!value) {
        this.rejectKeywordAt(index)
        return
      }

      this.formData.keywords[index] = value
      await this.$nextTick()
      const result = await this.fetchKeywordCheck(index, value)
      if (!result) return

      this.keywordConfirmIndexes = Object.entries(this.keywordCheckResults || {})
        .filter(([, entry]) => entry?.needsConfirmation && !entry?.confirmed)
        .map(([key]) => Number(key))

      if (!result?.needsConfirmation || result?.confirmed) {
        this.keywordConfirmIndexes = this.keywordConfirmIndexes.filter(i => i !== index)
      }

      if (this.keywordConfirmIndexes.length === 0) {
        this.keywordConfirmDialog = false
        this.submitDataset()
      }
    },
    confirmKeywordAt(index) {
      if (this.keywordCheckResults[index]) {
        this.keywordCheckResults[index] = { ...this.keywordCheckResults[index], confirmed: true }
      }
      this.keywordConfirmIndexes = this.keywordConfirmIndexes.filter(i => i !== index)
      if (this.keywordConfirmIndexes.length === 0) {
        this.keywordConfirmDialog = false
        this.submitDataset() // resume the chain — proceeds to the file-duplicate check
      }
    },
    rejectKeywordAt(index) {
      this.formData.keywords[index] = ''
      const results = { ...this.keywordCheckResults }
      delete results[index]
      this.keywordCheckResults = results
      this.keywordConfirmIndexes = this.keywordConfirmIndexes.filter(i => i !== index)
      if (this.keywordConfirmIndexes.length === 0) {
        this.keywordConfirmDialog = false
        // Not auto-resubmitting: a field was cleared, user should review before retrying.
      }
    },
    confirmAllPendingKeywords() {
      this.keywordConfirmIndexes.forEach(i => {
        if (this.keywordCheckResults[i]) {
          this.keywordCheckResults[i] = { ...this.keywordCheckResults[i], confirmed: true }
        }
      })
      this.keywordConfirmIndexes = []
      this.keywordConfirmDialog = false
      this.submitDataset()
    },
    closeKeywordConfirmDialog() {
      this.keywordConfirmDialog = false
      this.keywordConfirmIndexes = []
      this.keywordEditDrafts = {}
      this.keywordMenuOpenIndex = null
    },
    acceptKeywordSuggestion(index) {
      this.formData.keywords[index] = this.keywordSuggestions[index]
      // Accepting the suggestion means it now matches EarthPortal — mark it resolved.
      this.keywordCheckResults[index] = {
        checkedValue: this.formData.keywords[index],
        exactMatch: true,
        closestMatch: null,
        score: 1,
        needsConfirmation: false,
        confirmed: true
      }
      const s = { ...this.keywordSuggestions }
      delete s[index]
      this.keywordSuggestions = s
    },
    addSampleDate() {
      if (!Array.isArray(this.formData.sampleDate)) this.formData.sampleDate = []
      if (!Array.isArray(this.menuSampleDate)) this.menuSampleDate = []
      this.formData.sampleDate.push('')
      this.menuSampleDate.push(false)
    },
    removeSampleDate(idx) {
      if (Array.isArray(this.formData.sampleDate) && this.formData.sampleDate.length > 1) {
        this.formData.sampleDate.splice(idx, 1)
        if (Array.isArray(this.menuSampleDate)) this.menuSampleDate.splice(idx, 1)
      }
    },
    addSamplePeriod() {
      if (!Array.isArray(this.formData.samplePeriods)) this.formData.samplePeriods = []
      if (!Array.isArray(this.menuPeriodStart)) this.menuPeriodStart = []
      if (!Array.isArray(this.menuPeriodEnd)) this.menuPeriodEnd = []
      this.formData.samplePeriods.push({ start: '', end: '' })
      this.menuPeriodStart.push(false)
      this.menuPeriodEnd.push(false)
    },
    removeSamplePeriod(idx) {
      if (Array.isArray(this.formData.samplePeriods) && this.formData.samplePeriods.length > 1) {
        this.formData.samplePeriods.splice(idx, 1)
        if (Array.isArray(this.menuPeriodStart)) this.menuPeriodStart.splice(idx, 1)
        if (Array.isArray(this.menuPeriodEnd)) this.menuPeriodEnd.splice(idx, 1)
      }
    },
    async normalizeInstitutions(fd) {
      if (!fd) return
      try {
        // when resolving publisher
        if (fd.publisher) {
          try {
            const label = await this.institutionStore.fetchNameById(fd.publisher, false)
            fd.publisher = { id: fd.publisher, label }
          } catch (e) { console.error('Error fetching publisher name, using ID as label', e) }
        }

        // fundings -> keep array of objects
        if (Array.isArray(fd.fundings) && fd.fundings.length > 0) {
          const fetched = await Promise.all(fd.fundings.map(async (fid) => {
            if (!fid) return fid
            try {
              const label = await this.institutionStore.fetchNameById(fid, false)
              return { id: fid, label }
            } catch (e) {
              return { id: fid, label: String(fid) }
            }
          }))
          fd.fundings = fetched
        }

        // authors: set institution to object {id, label}
        for (const people of [fd.authors, fd.contributors]) {
          if (!Array.isArray(people)) continue
          await Promise.all(people.map(async (author) => {
            if (author && author.institution) {
              try {
                const label = await this.institutionStore.fetchNameById(author.institution, false)
                author.institution = { id: author.institution, label }
              } catch (e) {
                author.institution = { id: author.institution, label: String(author.institution) }
              }
            }
          }))
        }
      } catch (e) {
        console.error('Error normalizing institutions', e)
      }
    },
    handleDocumentClick(e) {
      const panelRef = this.$refs?.expansionPanelsRef
      const node = panelRef && (panelRef.$el || panelRef)
      if (!node) return

      // If click is inside the expansion panels, do nothing
      if (node.contains(e.target)) return

      // Ignore clicks on common interactive overlays so choosing a value in a menu
      // or datepicker won't close the panels. Add selectors as needed for custom components.
      const ignoreSelector = [
        'input', 'textarea', 'select',
        '.v-menu__content', '.v-select__content', '.v-list-item', '.v-dialog', '.v-overlay', '.v-menu', '.v-date-picker', '[role="listbox"]'
      ].join(', ')
      if (e.target.closest && e.target.closest(ignoreSelector)) return

      // Otherwise close all panels
      this.openPanel = null
    },
    removeOldFile(itemOrIdx) {
      // allow passing either the index or the file object
      const list = this.formData.datasetFileOld
      if (!list) return
      let idx = -1
      if (typeof itemOrIdx === 'number') {
        idx = itemOrIdx
      } else {
        idx = list.indexOf(itemOrIdx)
        if (idx === -1) {
          // try matching by name/url as fallback
          idx = list.findIndex(f => f && (f.name === itemOrIdx.name && f.url === itemOrIdx.url))
        }
      }
      if (idx >= 0 && list[idx]) {
        list[idx]._deleted = true
      }
    },
    removeNewFile(displayedIdx) {
      // displayedFiles = [...oldFiles, ...newFiles]
      const oldFilesCount = (this.formData.datasetFileOld || []).filter(f => f && !f._deleted).length
      const newIndex = displayedIdx - oldFilesCount

      // Prefer to remove from _confirmedFiles if present (modify flow)
      if (Array.isArray(this.formData._confirmedFiles) && newIndex >= 0 && newIndex < this.formData._confirmedFiles.length) {
        this.formData._confirmedFiles.splice(newIndex, 1)
      } else if (Array.isArray(this.formData.datasetFile) && newIndex >= 0 && newIndex < this.formData.datasetFile.length) {
        // addData flow or fallback: remove directly from datasetFile
        const nameToRemove = this.formData.datasetFile[newIndex] && this.formData.datasetFile[newIndex].name
        this.formData.datasetFile.splice(newIndex, 1)
        // also keep _confirmedFiles in sync
        if (Array.isArray(this.formData._confirmedFiles) && nameToRemove) {
          const cfIdx = this.formData._confirmedFiles.findIndex(f => f && f.name === nameToRemove)
          if (cfIdx !== -1) this.formData._confirmedFiles.splice(cfIdx, 1)
        }
      }
    },
    async downloadFile(file) {
      // Use axios api client so Authorization header and cookies are included
      try {
        const response = await api.get("/api/data/download/", {
          params: { url: file.url, download: false, dataset: this.formData.doi || this.formData.doiDraft || null },
          responseType: 'blob'
        });
        const blob = response.data
        const link = document.createElement('a')
        link.href = URL.createObjectURL(blob)
        link.download = file.name || 'download'
        document.body.appendChild(link)
        link.click()
        document.body.removeChild(link)
        URL.revokeObjectURL(link.href)
      } catch (e) {
        console.error('Download failed', e)
        this.snackbar.trigger({ message: 'Failed to download file', color: 'error' })
      }
    },
    // Convert flat lists to tree structure grouped by category
    async buildTree(list) {
      let localList = []

      // determine employer param from known keywords
      let employer_num = 'all'
      if (list === 'institutions') employer_num = '1'
      else if (list === 'funders') employer_num = '0'
      else if (list === 'publishers') employer_num = 'all'
      const response = await api.get('/api/entity/list', { params: { employer: employer_num } })
      localList = response.data.list || []

      // get categories from shared entity store (deduplicated & cached)
      const categoriesList = await this.institutionStore.getCategories()

      // Normalize entities: some local lists use `nom`, API uses `name` and `id`.
      const normalizeEntity = (e) => ({
        id: e.id,
        label: e.name,
        category_id: e.category.id,
      })

      const normalized = localList.map(normalizeEntity)

      const categoryItems = categoriesList.map(cat => {
        const children = normalized.filter(e => e.category_id == cat.id).map(e => ({ id: e.id, label: e.label }))
        return { id: cat.id, label: cat.name, children }
      }).filter(cat => cat.children && cat.children.length > 0)

      // Special handling: categories labeled 'no-child' mean their members should be
      // promoted as top-level entries
      const promoted = []
      const filteredCategoryItems = categoryItems.filter(cat => {
        const isNoChild = String(cat.label || '').includes('no-child')
        if (isNoChild) {
          // promote each child to top-level node
          cat.children.forEach(child => {
            promoted.push({ id: child.id, label: child.label })
          })
          return false
        }
        return true
      })

      const uncategorized = normalized.filter(e => !e.category_id).map(e => ({ id: e.id, label: e.label }))

      const result = [...filteredCategoryItems, ...promoted, ...uncategorized]

      return result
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
        this.snackbar.trigger({ message: 'Please enter a scientific domain name.', color: 'warning', icon: 'mdi-alert' })
        return
      }
      if (!this.altchaPayload) {
        this.snackbar.trigger({ message: 'Please complete the captcha before sending your request.', color: 'warning', icon: 'mdi-alert' })
        return
      }

      try {
        await api.post('/api/message', {
          authorId: 'ADMIN',
          subject: 'Scientific domain addition request',
          message: `Requested domain: ${domainName}\nSource: DatasetForm:${this.file_workflow}`,
          userEmail: this.authStore?.user?.email || undefined,
          userId: this.authStore?.user?.email || this.authStore?.user?.id || undefined,
          altcha: this.altchaPayload,
        })
        this.closeScientificDomainDialog()
        this.altchaPayload = null
        this.$refs.captchaWidget?.reset?.()
        this.snackbar.trigger({ message: 'Request sent. The domain will only be added after validation.', color: 'success', icon: 'mdi-check' })
      } catch (error) {
        console.error('Failed to send scientific domain request', error)
        this.snackbar.trigger({ message: 'Failed to send request. Please try again later.', color: 'error', icon: 'mdi-close' })
      }
    },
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
    resolveLabelToId(label) {
      if (!label) return null
      const normalize = (s) => String(s || '').trim().toLowerCase()
      const findInTree = (tree = []) => {
        for (const node of tree) {
          if (node.children && node.children.length) {
            for (const child of node.children) {
              if (normalize(child.label) === normalize(label)) return child.id
            }
          }
          if (normalize(node.label) === normalize(label)) return node.id
        }
        return null
      }
      return findInTree(this.institutionsTree) || findInTree(this.fundersTree) || findInTree(this.publisherTree) || null
    },
    findTreeLabelById(tree, id) {
      const target = String(id ?? '').trim()
      if (!target) return ''
      for (const node of tree || []) {
        if (String(node?.id ?? '').trim() === target) return String(node?.label || '')
        if (Array.isArray(node?.children)) {
          for (const child of node.children) {
            if (String(child?.id ?? '').trim() === target) return String(child?.label || '')
          }
        }
      }
      return ''
    },
    resolveEntityDisplayName(value, tree = []) {
      if (value === null || value === undefined || value === '') return ''
      if (typeof value === 'object') {
        if (value.label) return String(value.label)
        if (value.name) return String(value.name)
        if (value.id !== null && value.id !== undefined && value.id !== '') {
          const label = this.findTreeLabelById(tree, value.id)
          return label || String(value.id)
        }
        return ''
      }
      if (typeof value === 'number' || /^\d+$/.test(String(value).trim())) {
        const label = this.findTreeLabelById(tree, value)
        return label || String(value)
      }
      return String(value)
    },
    formatAuthorsForConflict(authors) {
      return (Array.isArray(authors) ? authors : []).map((author) => {
        if (!author || typeof author !== 'object') return String(author || '')
        const institution = this.resolveEntityDisplayName(author.institution, this.institutionsTree)
        return [author.firstname, author.lastname, author.email, author.orcid, institution].filter(Boolean).join(' | ')
      })
    },
    getConflictDisplayOptions() {
      return {
        display: {
          current: {
            publisher: (value) => this.resolveEntityDisplayName(value, this.publisherTree),
            fundings: (value) => (Array.isArray(value) ? value : [value]).map(v => this.resolveEntityDisplayName(v, this.fundersTree)).filter(Boolean),
            scientificDomains: (value) => (Array.isArray(value) ? value : [value]).map(v => this.resolveScientificDomainName(v)).filter(Boolean),
            authors: (value) => this.formatAuthorsForConflict(value)
          },
          new: {
            publisher: (value) => this.resolveEntityDisplayName(value, this.publisherTree),
            fundings: (value) => (Array.isArray(value) ? value : [value]).map(v => this.resolveEntityDisplayName(v, this.fundersTree)).filter(Boolean),
            scientificDomains: (value) => (Array.isArray(value) ? value : [value]).map(v => this.resolveScientificDomainName(v)).filter(Boolean),
            authors: (value) => this.formatAuthorsForConflict(value)
          }
        }
      }
    },
    hasScientificDomainValue(domain) {
      return this._df.hasScientificDomainValue(domain)
    },
    resolveScientificDomainId(domain) {
      if (!this.hasScientificDomainValue(domain)) return null
      if (typeof domain === 'number') return domain
      if (typeof domain === 'string') {
        const normalized = domain.trim().toLowerCase()
        const match = this.scientificDomains.find(item => String(item?.name || '').trim().toLowerCase() === normalized)
        return match?.id ?? domain
      }
      if (typeof domain === 'object') {
        if (domain.id !== null && domain.id !== undefined && domain.id !== '') return domain.id
        const normalized = String(domain.name || domain.label || '').trim().toLowerCase()
        const match = this.scientificDomains.find(item => String(item?.name || '').trim().toLowerCase() === normalized)
        return match?.id ?? null
      }
      return null
    },
    resolveScientificDomainName(domain) {
      if (!this.hasScientificDomainValue(domain)) return ''
      if (typeof domain === 'string') return domain.trim()
      if (typeof domain === 'object') return String(domain.name || domain.label || '').trim()
      const match = this.scientificDomains.find(item => item?.id === domain)
      return String(match?.name || '').trim()
    },
    normalizeScientificDomains(domains) {
      const seen = new Set()
      const normalized = (Array.isArray(domains) ? domains : [])
        .map(domain => this.resolveScientificDomainId(domain))
        .filter(domain => this.hasScientificDomainValue(domain))
        .filter(domain => {
          const key = typeof domain === 'number'
            ? `id:${domain}`
            : `name:${String(domain).trim().toLowerCase()}`
          if (seen.has(key)) return false
          seen.add(key)
          return true
        })
      return normalized.length > 0 ? normalized : [null]
    },
    prepareFormForSubmit(fd) {
      // Shallow-clone top-level to preserve File/Blob instances inside `datasetFile` and `datasetFileOld`.
      const payload = Object.assign({}, fd)
      payload.keywords = [...(fd.keywords || [])]
      for (const field of ['datasetFile', 'datasetFileOld', '_confirmedFiles']) {
        payload[field] = (fd[field] || []).map(file => file instanceof File ? file : { ...file })
      }

      const convertToId = (val) => {
        if (!val) return val
        if (typeof val === 'object') {
          if (val.id) return val.id
          if (val.label) {
            const id = this.resolveLabelToId(val.label)
            return id || val.label
          }
          return val
        }
        // string
        const id = this.resolveLabelToId(val)
        return id || val
      }

      // authors
      payload.authors = (fd.authors || []).map(a => {
        const inst = a.institution
        return Object.assign({}, a, { institution: convertToId(inst) })
      })
      payload.contributors = (fd.contributors || [])
        .filter(person => Object.values(person).some(value => value && String(value).trim()))
        .map(person => ({ ...person, institution: convertToId(person.institution) }))

      // publisher
      if (payload.publisher) {
        payload.publisher = convertToId(payload.publisher)
      }

      // fundings (array)
      payload.fundings = (payload.fundings || []).map(f => convertToId(f))
      payload.scientificDomains = this.normalizeScientificDomains(fd.scientificDomains)

      // citationDoi: only send entries with a non-empty DOI
      payload.citationDoi = (fd.citationDoi || []).filter(item => String(item?.doi || '').trim() !== '')

      return payload
    },
    // Open dataset details in a new tab so the form page remains intact
    openDatasetInNewTab(datasetObj) {
      if (!datasetObj) return
      const doi = datasetObj.doi || datasetObj.DOI
      if (!doi) return
      const href = `/data/show/${doi}`
      // prefix origin for full URL
      const url = href.startsWith('http') ? href : (window.location.origin + href)
      window.open(url, '_blank')
    },
    normalizeIncomingFiles(files) {
      const list = Array.isArray(files) ? files : Array.from(files || [])
      return list.filter(file => file && file.name)
    },
    toPlainFileObject(file) {
      if (!file) return null
      if (file instanceof File) {
        return {
          name: file.name,
          size: file.size,
          lastModified: file.lastModified,
          type: file.type,
          file,
          blob: file
        }
      }
      return file
    },
    getFilenameValidationMessage(name) {
      const filename = String(name || '')
      const ruleResult = this.rules.safeFileName()(filename)
      return ruleResult === true ? '' : String(ruleResult)
    },
    filterValidIncomingFiles(files) {
      const incoming = this.normalizeIncomingFiles(files)
      const validFiles = []
      const invalidMessages = []
      const rejectedByExtension = []

      incoming.forEach(file => {
        const nameMessage = this.getFilenameValidationMessage(file?.name)
        if (nameMessage) {
          invalidMessages.push(nameMessage)
          return
        }

        const extensionMessage = this.getExtensionValidationMessage(file?.name, file?.type)
        if (extensionMessage) {
          invalidMessages.push(extensionMessage)
          rejectedByExtension.push(file?.name)
          return
        }

        validFiles.push(file)
      })

      if (invalidMessages.length > 0) {
        this.fileInputValidationMessage = invalidMessages[0]
      } else {
        this.fileInputValidationMessage = ''
      }

      if (rejectedByExtension.length > 0) {
        const list = rejectedByExtension.filter(Boolean).join(', ')
        this.snackbar.trigger({
          message: rejectedByExtension.length === 1
            ? `"${list}" was not added: unsupported file type.`
            : `${rejectedByExtension.length} files were not added: unsupported file type (${list})`,
          color: 'error',
          icon: 'mdi-file-alert'
        })
      }

      return validFiles
    },
    appendFilesToAddWorkflow(files) {
      const incoming = this.filterValidIncomingFiles(files)
      incoming.forEach(file => {
        if (!this.formData.datasetFile.some(existing => existing.name === file.name)) {
          this.formData.datasetFile.push(file)
        }
      })
    },
    appendFilesToModifyWorkflow(files) {
      const incoming = this.filterValidIncomingFiles(files).map(this.toPlainFileObject)
      const confirmed = Array.isArray(this.formData._confirmedFiles) ? this.formData._confirmedFiles : []
      const newFiles = incoming.filter(file => !confirmed.some(existing => existing.name === file.name && existing.size === file.size && existing.lastModified === file.lastModified))
      this.formData._confirmedFiles = confirmed.concat(newFiles)
    },
    getAuthorAutocompleteKey(index) {
      const author = this.formData?.authors?.[index]
      if (author && !author._autocompleteKey) {
        this.authorAutocompleteCounter += 1
        author._autocompleteKey = `author-${this.authorAutocompleteCounter}`
      }
      return author?._autocompleteKey || `author-${index}`
    },
    ensureAuthorAutocompleteEntry(index) {
      const key = this.getAuthorAutocompleteKey(index)
      if (!this.authorAutocompleteState[key]) {
        this.authorAutocompleteState[key] = {
          searchByField: {
            firstname: '',
            lastname: '',
            email: '',
            orcid: ''
          },
          itemsByField: {
            firstname: [],
            lastname: [],
            email: [],
            orcid: []
          },
          loading: false,
          timeout: null,
          lastQuery: ''
        }
      }
      return this.authorAutocompleteState[key]
    },
    getAuthorAutocompleteSearch(index, field, fallback = '') {
      const entry = this.ensureAuthorAutocompleteEntry(index)
      return entry.searchByField[field] || fallback || ''
    },
    getAuthorAutocompleteItems(index, field) {
      return this.ensureAuthorAutocompleteEntry(index).itemsByField[field] || []
    },
    isAuthorAutocompleteQueryReady(index, field) {
      return (this.getAuthorAutocompleteSearch(index, field, '').trim().length >= 2)
    },
    isAuthorAutocompleteLoading(index) {
      return !!this.ensureAuthorAutocompleteEntry(index).loading
    },
    buildKeywordAutocompleteText() {
      const title = String(this.formData?.title || '').trim()
      const subtitle = String(this.formData?.subtitle || '').trim()
      const description = String(this.formData?.description || '').trim()
      return [title, subtitle, description].filter(Boolean).join(' ').trim()
    },
    async fetchKeywordAutocompleteSuggestions(force = false, typedKeyword = '') {
      const text = this.buildKeywordAutocompleteText()
      const contextKey = `${text}::${typedKeyword}`

      if (!force && this.keywordAutocompleteLastContextKey === contextKey && this.keywordAutocompleteItems.length > 0) {
        return
      }

      if (!text && !typedKeyword) {
        this.keywordAutocompleteItems = []
        return
      }

      this.keywordAutocompleteLoading = true
      try {
        const response = await api.get('/api/autocompletion/search-keywords', {
          params: {
            datasetID: window.location.pathname.split('/').pop()|| null,
            keyword: typedKeyword,
            limit: 20,
          }
        })

        const suggestions = Array.isArray(response?.data?.suggestions)
          ? response.data.suggestions
          : []

        this.keywordAutocompleteItems = suggestions
          .map(item => String(item || '').trim())
          .filter(Boolean)
      } catch (error) {
        console.error('Keyword autocomplete failed', error)
        this.keywordAutocompleteItems = []
      } finally {
        this.keywordAutocompleteLoading = false
        this.keywordAutocompleteLastContextKey = contextKey
      }
    },
    onKeywordInputFocus(index) {
      this.keywordMenuOpenIndex = index
      this.fetchKeywordAutocompleteSuggestions(false, this.formData.keywords[index] || '')
    },
    onKeywordTyped(index, query) {
      this.keywordMenuOpenIndex = index
      this.debounce('_keywordTypedTimer', () => {
        this.fetchKeywordAutocompleteSuggestions(true, query || '')
      }, 300)

      const value = String(query || '').trim()
      if (!value) {
        const results = { ...this.keywordCheckResults }
        delete results[index]
        this.keywordCheckResults = results
        const s = { ...this.keywordSuggestions }
        delete s[index]
        this.keywordSuggestions = s
        return
      }

      // Debounced check per keyword field, fired as the user types —
      // this is now the primary trigger for keyword-check, not submit.
      this.debounce('_keywordCheckTimer_' + index, () => {
        this.fetchKeywordCheck(index, value)
      }, 500)
    },
    buildUserAutocompleteLabel(user) {
      const name = [user.firstname, user.lastname].filter(Boolean).join(' ').trim()
      if (name && user.email && user.orcid) return `${name} (${user.email}) ${user.orcid}`
      else if (name && user.email) return `${name} (${user.email})`
    },
    normalizeUserAutocompleteSuggestion(suggestion, field) {
      if (typeof suggestion === 'string') {
        return {
          firstname: '',
          lastname: '',
          email: '',
          institution: '',
          orcid: '',
          label: suggestion,
          value: suggestion
        }
      }

      const firstname = String(suggestion?.firstname || suggestion?.firstName || suggestion?.given_name || '').trim()
      const lastname = String(suggestion?.lastname || suggestion?.lastName || suggestion?.family_name || suggestion?.name || '').trim()
      const email = String(suggestion?.email || suggestion?.mail || suggestion?.userEmail || '').trim()
      const institution = suggestion?.institution || suggestion?.affiliation || ''
      const orcid = String(suggestion?.orcid || suggestion?.orcid_sub || '').trim()
      const label = String(suggestion?.label || this.buildUserAutocompleteLabel({ firstname, lastname, email, orcid, value: suggestion?.value }))
      const fallbackValue = field === 'firstname'
        ? firstname
        : field === 'lastname'
          ? lastname
          : email

      return {
        firstname,
        lastname,
        email,
        institution,
        orcid,
        label,
        value: String(suggestion?.value || fallbackValue || label).trim()
      }
    },
    extractUserAutocompleteSuggestions(responseData) {
      const source = Array.isArray(responseData)
        ? responseData
        : responseData?.suggestions || responseData?.users || responseData?.results || []
      return Array.isArray(source) ? source : []
    },
    mapUserAutocompleteItems(suggestions) {
      const normalized = suggestions
        .map(item => this.normalizeUserAutocompleteSuggestion(item, 'firstname'))
        .filter(item => item.label)

      return {
        firstname: normalized.map(user => ({ ...user, value: user.firstname || user.label })),
        lastname: normalized.map(user => ({ ...user, value: user.lastname || user.label })),
        email: normalized.map(user => ({ ...user, value: user.email || user.label })),
        orcid: normalized.map(user => ({ ...user, value: user.orcid || user.label }))
      }
    },
    async fetchAuthorAutocomplete(index, query) {
      const entry = this.ensureAuthorAutocompleteEntry(index)
      entry.loading = true
      entry.lastQuery = query

      try {
        const response = await api.get('/api/autocompletion/users', {
          params: { q: query, limit: 10 }
        })
        const itemsByField = this.mapUserAutocompleteItems(this.extractUserAutocompleteSuggestions(response.data))
        entry.itemsByField = itemsByField
      } catch (error) {
        console.error('Author autocomplete failed', error)
        entry.itemsByField = { firstname: [], lastname: [], email: [], orcid: [] }
      } finally {
        entry.loading = false
      }
    },
    onAuthorAutocompleteSearch(index, field, query) {
      const entry = this.ensureAuthorAutocompleteEntry(index)
      const normalizedQuery = typeof query === 'string' ? query : ''
      entry.searchByField[field] = normalizedQuery

      const author = this.formData?.authors?.[index]
      if (author) {
        // Keep manual typing in sync with form model even without selecting a suggestion.
        author[field] = normalizedQuery
      }

      if (entry.timeout) clearTimeout(entry.timeout)

      if (!normalizedQuery || normalizedQuery.trim().length < 2) {
        entry.itemsByField = { firstname: [], lastname: [], email: [], orcid: [] }
        entry.loading = false
        return
      }

      entry.timeout = setTimeout(() => {
        this.fetchAuthorAutocomplete(index, normalizedQuery.trim())
      }, 300)
    },
    onAuthorAutocompleteSelect(index, field, value) {
      const author = this.formData.authors[index]
      if (!author) return

      const entry = this.ensureAuthorAutocompleteEntry(index)
      if (!value) {
        // Vuetify emits null when no item is selected; keep typed text instead of clearing it.
        const typedValue = (entry.searchByField[field] || '').trim()
        author[field] = typedValue
        entry.searchByField[field] = typedValue
        return
      }

      if (typeof value === 'string') {
        author[field] = value
        entry.searchByField[field] = value
        return
      }

      const selectedItem = this.normalizeUserAutocompleteSuggestion(value, field)
      author[field] = selectedItem[field] || selectedItem.value || ''
      entry.searchByField[field] = author[field]

      author.firstname = selectedItem.firstname || author.firstname
      author.lastname = selectedItem.lastname || author.lastname
      author.email = selectedItem.email || author.email
      author.orcid = selectedItem.orcid || author.orcid
      author.institution = selectedItem.institution || author.institution

      // Set the specific field value first
      const fieldValue = selectedItem[field] || ''
      author[field] = fieldValue

      // Sync all search texts so each combobox displays its own field value, not the label
      entry.searchByField.firstname = author.firstname || ''
      entry.searchByField.lastname = author.lastname || ''
      entry.searchByField.email = author.email || ''
      entry.searchByField.orcid = author.orcid || ''

      // Clear the items immediately so the dropdown closes cleanly
      entry.itemsByField = { firstname: [], lastname: [], email: [], orcid: [] }
    },
    openAddFileDialog() {
      if (this.$refs.addFileInputRef) this.$refs.addFileInputRef.click()
    },
    openModifyFileDialog() {
      if (this.$refs.modifyFileInputRef) this.$refs.modifyFileInputRef.click()
    },
    onAddFileInputChange(event) {
      this.appendFilesToAddWorkflow(event.target.files)
      event.target.value = ''
    },
    onModifyFileInputChange(event) {
      this.appendFilesToModifyWorkflow(event.target.files)
      event.target.value = ''
    },
    onAddDrop(event) {
      this.isAddDropzoneDragging = false
      this.appendFilesToAddWorkflow(event.dataTransfer?.files)
    },
    onModifyDrop(event) {
      this.isModifyDropzoneDragging = false
      this.appendFilesToModifyWorkflow(event.dataTransfer?.files)
    },
    removeFile(idx) {
      this.formData.datasetFile.splice(idx, 1)
    },
    showAbbreviationExplain(abbreviation) {
      this.abbreviationToExplain = abbreviations[abbreviation]
      this.showAbbreviationHelp = true
    },
    async autoLoadMetadataHelp() {
      try {
        const searchTerms = []
        if (this.formData.title?.trim()) searchTerms.push(this.formData.title)
        if (this.formData.description?.trim()) searchTerms.push(this.formData.description)
          ; (this.formData.methodologyKeywords || []).forEach(k => { if (k.keyword?.trim() && k.description?.trim()) searchTerms.push(k.keyword) })
          ; (this.formData.scientificDomains || []).forEach(domain => {
            const scientificDomainName = this.resolveScientificDomainName(domain)
            if (scientificDomainName) searchTerms.push(scientificDomainName)
          })
        if (Array.isArray(this.formData.sampleType)) {
          this.formData.sampleType.forEach(s => { if (s && s.trim()) searchTerms.push(s) })
        }
        ; (this.formData.measurements || []).forEach(m => { if (m.nature?.trim()) searchTerms.push(m.nature); if (m.abbreviation?.trim()) searchTerms.push(m.abbreviation) })
        const query = searchTerms.filter(t => t?.trim()).join(' ')
        this.metadataHelpQuery = query
        this.metadataHelpLoading = true
        this.metadataHelpResults = []
        this.showMetadataHelpDialog = true
        this.loadUserDatasetsForDialog()
        if (!query.trim()) {
          this.metadataHelpLoading = false
          this.snackbar.trigger({ message: 'Please fill in at least title or description to use metadata help', color: 'warning', icon: 'mdi-alert' })
          return
        }
        const response = await api.get('/api/semantic-search', { params: { q: query } })
        if (response?.data) this.metadataHelpResults = response.data.results || []
      } catch (error) {
        console.error('Error fetching metadata help results:', error)
        this.snackbar.trigger({ message: error.response?.data?.error || 'Failed to fetch metadata help results', color: 'error', icon: 'mdi-close' })
      } finally {
        this.metadataHelpLoading = false
      }
    },
    mapDatasetToDialogItem(dataset) {
      const metadata = dataset?.metadata || {}
      return {
        id: dataset?.id,
        title: dataset?.title || '-',
        description: dataset?.description || '-',
        category: dataset?.categories || [],
        auteurs: dataset?.authors || [],
        date: dataset?.createdAt || '',
        sampleDate: dataset?.sampleDate || '',
        samplePeriods: dataset?.samplePeriods || '',
        institution: dataset?.institutions || '',
        doi: dataset?.doi || ''
      }
    },
    async loadUserDatasetsForDialog() {
      this.userMetadataLoading = true
      try {
        const userId = this.authStore.user.id
        if (!userId) { this.userMetadataResults = []; return }
        const response = await api.get('/api/data/search', { params: { userId } })
        const data = response.data
        let datasets = []
        if (Array.isArray(data)) datasets = data
        else if (data.datasets && Array.isArray(data.datasets)) datasets = data.datasets
        else if (data.results && Array.isArray(data.results)) datasets = data.results
        this.userMetadataResults = datasets.map(this.mapDatasetToDialogItem)
      } catch (error) {
        console.error('Error loading user datasets:', error)
        this.userMetadataResults = []
      } finally {
        this.userMetadataLoading = false
      }
    },
    async handleDatasetSelectedWrapper(dataset) {
      await this._df.handleDatasetSelected(dataset, {
        closeDialog: () => { this.showMetadataHelpDialog = false },
        setLoading: (val) => { this.loading = val },
        setConflicts: (conflicts) => { this.mergeConflicts = conflicts },
        setPendingDataset: (ds) => { this.pendingDataset = ds },
        showMergeDialog: () => { this.showMergeConfirmDialog = true },
        formData: { value: this.formData },
        conflictDisplayOptions: this.getConflictDisplayOptions()
      })
    },
    async handleTemplateFileSelected(file) {
      if (!file) return

      try {
        const text = await file.text()
        const parsed = JSON.parse(text)

        if (!parsed || typeof parsed !== 'object') {
          throw new Error('The selected file does not contain a valid JSON object')
        }

        this.ensureFormDefaults(this.formData)
        const normalizedTemplate = this._df.normalizeTemplateMetadata(parsed)
        const formDataRef = { value: this.formData }
        const conflicts = this._df.checkConflicts(normalizedTemplate, formDataRef, this.getConflictDisplayOptions())

        if (conflicts.length > 0) {
          this.mergeConflicts = conflicts
          this.pendingDataset = {
            ...normalizedTemplate,
            __mergeFullMeta: true
          }
          this.showMergeConfirmDialog = true
          this.showMetadataHelpDialog = false
          return
        }

        this._df.mergeDataset(normalizedTemplate, formDataRef, true)

        await this.$nextTick()
        const validationResult = this.$refs.form?.validate
          ? await this.$refs.form.validate()
          : false
        const isTemplateValid = typeof validationResult === 'boolean'
          ? validationResult
          : !!validationResult?.valid

        this.missingFields = []
        this.showMissingFieldsDialog = false

        if (!isTemplateValid) {
          this.snackbar.trigger({
            message: 'Template loaded, but some fields are invalid. Please review highlighted fields.',
            color: 'warning',
            icon: 'mdi-alert'
          })
        }

        this.hasUserInteracted = true
        this.showMetadataHelpDialog = false
      } catch (error) {
        console.error('Failed to load metadata template file:', error)
        this.snackbar.trigger({
          message: 'Failed to load metadata template JSON file',
          color: 'error',
          icon: 'mdi-close'
        })
      }
    },
    onMergeConfirm(choices) {
      this._df.handleMergeConfirm(choices, { value: this.formData }, { value: this.pendingDataset }, () => {
        this.showMergeConfirmDialog = false
        this.pendingDataset = null
      })
    },
    handleMergeCancel(closeCb) {
      this._df.handleMergeCancel(closeCb)
    },
    handleShowAutoload() {
      const conceptToExplain = { value: this.conceptToExplain }
      const showConceptHelp = { value: this.showConceptHelp }

      this._df.showAutoload(conceptToExplain, showConceptHelp)

      this.conceptToExplain = conceptToExplain.value
      this.showConceptHelp = showConceptHelp.value
    },
    async generateKeywords() {
      try {
        const response = await api.get('/api/autocompletion/annotator-keywords', {
          params: {
            title: this.formData?.title || '',
            subtitle: this.formData?.subtitle || '',
            description: this.formData?.description || '',
            limit: 10
          },
        })
        this.generatedKeywords = response.data.suggestions
        this.showKeywordSuggestions = true
      } catch (error) {
        console.error('Error generating keywords:', error)
        this.snackbar.trigger({message: 'Failed to generate keywords', color: 'error', icon: 'mdi-close' })
      }
    },
    selectKeywordSuggestion(suggestion) {
      if (!suggestion || typeof suggestion !== 'string') return
      if (!Array.isArray(this.formData?.keywords)) this.formData.keywords = []
      if (this.formData?.keywords.includes(suggestion)) {
        this.formData.keywords.splice(this.formData.keywords.indexOf(suggestion), 1)
      }
      else{
        this.formData.keywords.push(suggestion)
        // Remove empty strings if any
        this.formData.keywords = this.formData.keywords.filter(k => k && k.trim() !== '')
      }
    },
    addAuthor() { this._df.createArrayHelpers({ value: this.formData }).addAuthor() },
    removeAuthor(index) { this._df.createArrayHelpers({ value: this.formData }).removeAuthor(index) },
    addMeasurement() { this._df.createArrayHelpers({ value: this.formData }).addMeasurement() },
    removeMeasurement(index) { this._df.createArrayHelpers({ value: this.formData }).removeMeasurement(index) },
    addScientificDomain() { this._df.createArrayHelpers({ value: this.formData }).addScientificDomain() },
    removeScientificDomain(index) { this._df.createArrayHelpers({ value: this.formData }).removeScientificDomain(index) },
    addFunding() { this._df.createArrayHelpers({ value: this.formData }).addFunding() },
    removeFunding(index) { this._df.createArrayHelpers({ value: this.formData }).removeFunding(index) },
    addSamplingPoint() { this._df.createArrayHelpers({ value: this.formData }).addSamplingPoint() },
    removeSamplingPoint(index) { this._df.createArrayHelpers({ value: this.formData }).removeSamplingPoint(index) },
    addAdditionalField() { this._df.createArrayHelpers({ value: this.formData }).addAdditionalField() },
    removeAdditionalField(index) { this._df.createArrayHelpers({ value: this.formData }).removeAdditionalField(index) },
    addMethodologyKeyword() { this._df.createArrayHelpers({ value: this.formData }).addMethodologyKeyword() },
    removeMethodologyKeyword(index) { this._df.createArrayHelpers({ value: this.formData }).removeMethodologyKeyword(index) },
    addMethodologyAcronym() { this._df.createArrayHelpers({ value: this.formData }).addMethodologyAcronym() },
    removeMethodologyAcronym(index) { this._df.createArrayHelpers({ value: this.formData }).removeMethodologyAcronym(index) },
    addKeyword() { this._df.createArrayHelpers({ value: this.formData }).addKeyword() },
    removeKeyword(index) { this._df.createArrayHelpers({ value: this.formData }).removeKeyword(index) },
    addCitationDoi() { this._df.createArrayHelpers({ value: this.formData }).addCitationDoi() },
    removeCitationDoi(index) { this._df.createArrayHelpers({ value: this.formData }).removeCitationDoi(index) },
    addSampleType() { this._df.createArrayHelpers({ value: this.formData }).addSampleType() },
    removeSampleType(index) { this._df.createArrayHelpers({ value: this.formData }).removeSampleType(index) },
    async saveDraftWrapper() {
      const validations = this._df.createValidationComputed({ value: this.formData })
      const normalizedDraftDomains = this.normalizeScientificDomains(this.formData.scientificDomains).filter(d => d !== null && d !== undefined)
      const hasExistingDraftIdentifier = !!(this.formData?.draftId || this.formData?.id || this.formData?.draftDoi)
      const shouldCreateNewDraft = this.file_workflow === 'addData' && !hasExistingDraftIdentifier
      this.startUpload('draft')
      try {
        await this._df.saveDraft(this.formData, {
          onUploadProgress: (p) => { this.uploadProgress = p },
          setSubmitting: (val) => { this.draftSubmitting = val },
          validMethodologyKeywords: validations.validMethodologyKeywords,
          validMethodologyAcronyms: validations.validMethodologyAcronyms,
          validScientificDomains: { value: normalizedDraftDomains },
          validMeasurements: validations.validMeasurements,
          validSamplingPoints: validations.validSamplingPoints,
          navigateToDataset: (doi) => this.router.push({ path: `/data/show/${doi}` })
        }, shouldCreateNewDraft)
      } finally { this.endUpload() }
    },
    ensureFormDefaults(fd) {
      if (!fd) return
      fd.title = fd.title ?? ''
      fd.subtitle = fd.subtitle ?? ''
      fd.language = fd.language ?? ''
      fd.authors = Array.isArray(fd.authors) && fd.authors.length > 0 ? fd.authors : [{ firstname: this.authStore?.user?.firstname || '', lastname: this.authStore?.user?.name || '', email: this.authStore?.user?.email || '', orcid: this.authStore?.user?.orcid_sub || '', institution: this.authStore?.user?.institution || '' }]
      fd.contributors = Array.isArray(fd.contributors) ? fd.contributors : []
      fd.description = fd.description ?? ''
      fd.publisher = fd.publisher ?? ''
      fd.scientificDomains = Array.isArray(fd.scientificDomains) ? fd.scientificDomains : [null]
      fd.measurements = Array.isArray(fd.measurements) && fd.measurements.length > 0 ? fd.measurements : [{ nature: '', abbreviation: '', unit: '' }]
      fd.noMeasurement = fd.noMeasurement ?? true
      if (!Array.isArray(fd.sampleType)) {
        if (typeof fd.sampleType === 'string' && fd.sampleType.trim() !== '') {
          fd.sampleType = [fd.sampleType]
        } else {
          fd.sampleType = []
        }
      } else if (fd.sampleType.length === 0) {
        fd.sampleType = []
      }
      fd.sampleDateType = fd.sampleDateType ?? 'date'
      // Always enforce arrays for sampleDate and samplePeriods
      if (!Array.isArray(fd.sampleDate)) fd.sampleDate = []
      if (!Array.isArray(fd.samplePeriods)) fd.samplePeriods = []
      if (fd.sampleDateType === 'date') {
        if (fd.sampleDate.length === 0) fd.sampleDate = ['']
        // Always keep samplePeriods as array of objects
        if (fd.samplePeriods.length === 0) fd.samplePeriods = [{ start: '', end: '' }]
        // Sync menuSampleDate
        if (!Array.isArray(this.menuSampleDate) || this.menuSampleDate.length !== fd.sampleDate.length) {
          this.menuSampleDate = fd.sampleDate.map(() => false)
        }
        this.menuPeriodStart = fd.samplePeriods.map(() => false)
        this.menuPeriodEnd = fd.samplePeriods.map(() => false)
      } else {
        if (fd.samplePeriods.length === 0) fd.samplePeriods = [{ start: '', end: '' }]
        fd.sampleDate = fd.sampleDate.length > 0 ? fd.sampleDate : ['']
        // Sync menuPeriodStart/End
        if (!Array.isArray(this.menuPeriodStart) || this.menuPeriodStart.length !== fd.samplePeriods.length) {
          this.menuPeriodStart = fd.samplePeriods.map(() => false)
        }
        if (!Array.isArray(this.menuPeriodEnd) || this.menuPeriodEnd.length !== fd.samplePeriods.length) {
          this.menuPeriodEnd = fd.samplePeriods.map(() => false)
        }
        this.menuSampleDate = fd.sampleDate.map(() => false)
      }
      fd.samplingPoints = Array.isArray(fd.samplingPoints) && fd.samplingPoints.length > 0 ? fd.samplingPoints : [{ name: '', coordinateSystem: 'WGS84 Greenwich', abbreviation: '', longitude: '', latitude: '', elevation: '', description: '' }]
      if (Array.isArray(fd.samplingPoints)) {
        fd.samplingPoints = fd.samplingPoints.map(sp => ({
          ...sp,
          coordinateSystem: sp?.coordinateSystem === 'WGS84 Greenwich' || !sp?.coordinateSystem ? 'WGS84 Greenwich' : 'WGS84 Greenwich'
        }))
      }
      fd.license = fd.license ?? ''
      fd.accessType = fd.accessType ?? ''
      fd.embargoDate = fd.embargoDate ?? ''
      fd.datasetFile = Array.isArray(fd.datasetFile) ? fd.datasetFile : []
      fd.datasetFileOld = Array.isArray(fd.datasetFileOld) ? fd.datasetFileOld : []
      fd._confirmedFiles = Array.isArray(fd._confirmedFiles) ? fd._confirmedFiles : []
      fd.keywords = Array.isArray(fd.keywords) ? fd.keywords : ['']
      fd.fundings = Array.isArray(fd.fundings) ? fd.fundings : ['']
      fd.methodologyKeywords = Array.isArray(fd.methodologyKeywords) && fd.methodologyKeywords.length > 0 ? fd.methodologyKeywords : [{ keyword: 'sampling method', description: '' }]
      fd.methodologyAcronyms = Array.isArray(fd.methodologyAcronyms) ? fd.methodologyAcronyms : [{ acronym: '', description: '' }]
      // Always normalize to { doi, author, title } objects so v-model bindings on
      // .doi/.author/.title work; handles legacy plain-string entries too.
      fd.citationDoi = normalizeCitationDoiList(fd.citationDoi)
      fd.igsn = fd.igsn ?? ''
      fd.swhid = fd.swhid ?? ''
      fd.RAiD = fd.RAiD ?? ''
      fd.pidinst = fd.pidinst ?? ''
      fd.grantid = fd.grantid ?? ''
      fd.additionalFields = Array.isArray(fd.additionalFields) ? fd.additionalFields : []
      fd.draft = fd.draft ?? false
    },
    debounce(key, fn, wait) {
      if (this[key]) clearTimeout(this[key])
      this[key] = setTimeout(fn, wait)
    },
    checkTitleOnServer(title) {
      const sequence = ++this.titleCheckSequence
      this.titleChecking = true
      this.debounce('_checkTitleTimer', () => this.verifyTitle(title, sequence), 550)
    },
    checkFilesOnServer() {
      const sequence = ++this.fileCheckSequence
      this.fileChecking = true
      this.fileDuplicatesConfirmed = false
      this.confirmedFileCheckKey = null
      this.debounce('_checkFilesTimer', () => this.verifyFiles(sequence), 700)
    },
    fileCheckKey() {
      const confirmed = this.formData._confirmedFiles?.length ? this.formData._confirmedFiles : (this.formData.datasetFile || [])
      return JSON.stringify([...new Set([
        ...confirmed.map(file => file?.name),
        ...(this.formData.datasetFileOld || []).filter(file => file && !file._deleted).map(file => file.name)
      ].filter(Boolean))].sort())
    },
    duplicateResults(data) {
      if (Array.isArray(data)) return data
      if (Array.isArray(data?.duplicates)) return data.duplicates
      throw new Error('Invalid duplicate verification response')
    },
    async verifyTitle(title, sequence) {
      try {
        const resp = title?.trim() ? await api.get('/api/data/searchDuplicate', { params: { title } }) : { data: [] }
        if (sequence !== this.titleCheckSequence || title !== this.formData.title) return false
        const duplicates = this.duplicateResults(resp.data)
        const currentId = window.location.href.split('/').pop()
        const other = duplicates.find(d => String(d.id) !== String(currentId))
        this.titleDuplicateMessage = other ? 'This title is already used by another dataset' : ''
        this.titleDuplicateDataset = other || null
        return true
      } catch (error) {
        console.error('Title duplicate check failed', error)
        this.snackbar.trigger({ message: 'Title verification failed. Please try again.', color: 'error', icon: 'mdi-alert' })
        return false
      } finally {
        if (sequence === this.titleCheckSequence) this.titleChecking = false
      }
    },
    async verifyFiles(sequence) {
      const key = this.fileCheckKey()
      try {
        const results = await Promise.all(JSON.parse(key).map(async name => {
          const resp = await api.get('/api/data/searchDuplicate', { params: { filename: name } })
          const duplicates = this.duplicateResults(resp.data)
          const currentId = window.location.href.split('/').pop()
          return [name, duplicates.find(d => String(d.id) !== String(currentId))]
        }))
        if (sequence !== this.fileCheckSequence || key !== this.fileCheckKey()) return false
        this.fileDuplicateMessages = Object.fromEntries(results.filter(([, other]) => other).map(([name]) => [name, `File name "${name}" is already used by another dataset`]))
        this.fileDuplicateDatasetMap = Object.fromEntries(results.filter(([, other]) => other))
        this.checkedFileConfirmationKey = JSON.stringify([key, results.filter(([, other]) => other).map(([name, other]) => [name, other.id])])
        return true
      } catch (error) {
        console.error('File duplicate check failed', error)
        this.snackbar.trigger({ message: 'File verification failed. Please try again.', color: 'error', icon: 'mdi-alert' })
        return false
      } finally {
        if (sequence === this.fileCheckSequence) this.fileChecking = false
      }
    },
    handleFirstFieldChange() {
      // Auto-draft is only enabled in 'addData' workflow, NOT in 'modifyData' workflow
      if (this.file_workflow === 'modifyData' && !this.formData.draft) {
        return
      }

      // Ignore programmatic/default-value updates; only react after real user interaction.
      if (!this.hasUserInteracted) {
        return
      }

      if (!this.hasDraftCreated && !this.formData.draft) {
        // First field change in addData mode: create draft
        if (this.isCreatingAutoDraft) return
        this.createAutoDraft()
      } else {
        // Subsequent changes in addData mode: update existing draft with debounce
        this.handleAutosaveDraft()
      }
    },
    markUserInteracted() {
      this.hasUserInteracted = true
    },
    async createAutoDraft() {
      if (this.isCreatingAutoDraft) return
      this.isCreatingAutoDraft = true
      try {
        // Check if user email is available before creating draft
        if (!this.formData.authors[0]?.email) {
          return
        }

        const validations = this._df.createValidationComputed({ value: this.formData })

        await this._df.autoSaveDraft(
          this.formData,
          validations,
          true, // isNew
          {
            onSuccess: (doi) => {
              // autoSaveDraft stores both draftId and draftDoi in formData
              this.hasDraftCreated = true
            },
            onError: (error) => {
            }
          }
        )
      } catch (error) {
        console.error('[Auto-Draft] Unexpected error:', error)
      } finally {
        this.isCreatingAutoDraft = false
      }
    },
    handleAutosaveDraft() {
      // Auto-update is disabled in 'modifyData' workflow - manual save only
      if ((this.file_workflow === 'modifyData' || !this.hasDraftCreated) && !this.formData.draft) {
        return
      }

      // Debounce the auto-save to avoid excessive API calls (only in addData mode)
      this.debounce('_draftAutosaveTimer', async () => {
        await this.updateAutoDraft()
      }, 3000) // Wait 3 seconds after last change before saving
    },
    async updateAutoDraft() {
      try {
        const validations = this._df.createValidationComputed({ value: this.formData })

        await this._df.autoSaveDraft(
          this.formData,
          validations,
          false, // isNew
        )
      } catch (error) {
        console.error('[Auto-Draft] Unexpected update error:', error)
      }
    },
    fileRule(files) {
      const names = Array.isArray(files) ? files.map(f => f.name) : [files && files.name].filter(Boolean)
      for (const n of names) {
        const safeNameRuleResult = this.rules.safeFileName()(n)
        if (safeNameRuleResult !== true) return safeNameRuleResult
        if (this.fileDuplicateMessages[n]) return this.fileDuplicateMessages[n]
        if (this.fileDuplicateMessages.__generic__) return this.fileDuplicateMessages.__generic__
      }
      return true
    },
    titleDuplicateRule() {
      return this.titleDuplicateMessage ? this.titleDuplicateMessage : true
    },
    // Static mapping between expansion panel index and its visual metadata.
    // We reuse the same icon + color in the validation popup.
    getPanelMetaByIndex(panelIndex) {
      const panelMeta = [
        { title: 'General Information', icon: 'mdi-information', iconColor: 'blue-darken-4' },
        { title: 'Institutional Information', icon: 'mdi-flask', iconColor: 'red-darken-4' },
        { title: 'Contributors', icon: 'mdi-account-multiple', iconColor: 'orange-darken-4' },
        { title: 'Sample Information', icon: 'mdi-microscope', iconColor: 'red-darken-4' },
        { title: 'Methodology', icon: 'mdi-pencil', iconColor: 'orange-darken-4' },
        { title: 'Other Identifiers', icon: 'mdi-link', iconColor: 'orange-darken-4' },
        { title: 'License & Access Control', icon: 'mdi-lock', iconColor: 'yellow-darken-3' },
        { title: 'Additional Fields', icon: 'mdi-plus-circle', iconColor: 'turquoise' },
        { title: 'Dataset File', icon: 'mdi-file-upload', iconColor: 'turquoise' }
      ]
      return panelMeta[panelIndex] || { title: '', icon: 'mdi-alert-circle', iconColor: 'warning' }
    },
    // Reverse lookup when we only know the panel name and need icon/iconColor.
    getPanelMetaByTitle(panelTitle) {
      if (!panelTitle) return { title: '', icon: 'mdi-alert-circle', iconColor: 'warning' }
      const all = Array.from({ length: 9 }, (_, idx) => this.getPanelMetaByIndex(idx))
      return all.find(meta => meta.title === panelTitle) || { title: panelTitle, icon: 'mdi-alert-circle', iconColor: 'warning' }
    },
    // Heuristic mapping from a field label to the panel it most likely belongs to.
    // This is mainly used for "missing required fields" where we only get label text.
    inferPanelFromFieldLabel(fieldLabel) {
      const label = String(fieldLabel || '').trim()
      if (!label) return ''

      if (/^(author|contributor)\s+\d+\s+/i.test(label)) return 'Contributors'
      if (/^(title|subtitle|language|description)$/i.test(label)) return 'General Information'
      if (/scientific\s+domain/i.test(label)) return 'General Information'
      if (/^publisher\/?editor$/i.test(label)) return 'Institutional Information'
      if (/^(license|access\s+type|embargo\s+until)$/i.test(label)) return 'License & Access Control'
      if (/^dataset\s+file$/i.test(label)) return 'Dataset File'

      return ''
    },
    // Optional section inference from the label string itself.
    // Example: "Author 2 Email" -> section "Author 2".
    inferSectionFromFieldLabel(fieldLabel, panelTitle = '') {
      const label = String(fieldLabel || '').trim()
      if (!label) return ''

      const authorMatch = label.match(/^(Author|Contributor)\s+\d+/i)
      if (authorMatch) return authorMatch[0]

      if (panelTitle === 'General Information') {
        if (/scientific\s+domain/i.test(label)) return 'Scientific Domains'
      }

      if (panelTitle === 'Institutional Information') {
        if (/publisher\/?editor/i.test(label)) return 'Publisher'
      }

      if (panelTitle === 'License & Access Control') {
        if (/embargo/i.test(label)) return 'Embargo'
      }

      return ''
    },
    // DOM-based section inference for invalid fields.
    // We climb parent containers to find the nearest section heading
    // (for example "Procedure", "Acronyms", "Measurements").
    inferSectionFromNode(node, panelTitle = '') {
      if (!node || !node.closest) return ''

      if (panelTitle === 'Contributors') {
        const authorBlock = node.closest('.pa-4.border-light.rounded')
        const authorLabel = authorBlock?.querySelector('.text-body-2.font-weight-bold')
        if (authorLabel?.textContent?.trim()) {
          return authorLabel.textContent.trim()
        }
      }

      let current = node
      while (current && current !== this.$el) {
        if (current.matches && current.matches('.pa-4.border-light.rounded, .pa-3.bg-light.rounded, .pa-4.bg-light.rounded')) {
          const h5Heading = current.querySelector('h5.text-body-2.font-weight-bold')
          if (h5Heading?.textContent?.trim()) {
            return h5Heading.textContent.trim()
          }
        }
        current = current.parentElement
      }

      return ''
    },
    // Normalize any raw field label into a dialog entry object used by the popup.
    // Output includes: icon, iconColor, and displayText.
    toDialogFieldEntry(fieldLabel, options = {}) {
      const label = String(fieldLabel || '').trim()
      if (!label) {
        return {
          key: 'invalid-field',
          icon: 'mdi-alert-circle',
          iconColor: 'warning',
          displayText: 'Unknown field',
          panelTitle: '',
          section: '',
          field: ''
        }
      }

      const explicitPanelTitle = options.panelTitle || ''
      const inferredPanelTitle = this.inferPanelFromFieldLabel(label)
      const panelTitle = explicitPanelTitle || inferredPanelTitle
      const panelMeta = panelTitle ? this.getPanelMetaByTitle(panelTitle) : { title: '', icon: 'mdi-alert-circle', iconColor: 'warning' }

      const sectionFromNode = options.section || ''
      const sectionFromLabel = this.inferSectionFromFieldLabel(label, panelMeta.title)
      const section = sectionFromNode || sectionFromLabel

      // Avoid repeating section words in the final field text.
      // Example: "Author 1 Email" with section "Author 1" => "Email".
      const field = section && label.startsWith(`${section} `)
        ? label.replace(`${section} `, '').trim()
        : label

      // Final user-facing sentence shown in the dialog.
      // Format: "Panel - Section: Field" (or "Panel: Field" if no section).
      const displayText = panelMeta.title
        ? `${panelMeta.title}${section && section !== panelMeta.title ? ` - ${section}` : ''}: ${field}`
        : field

      return {
        key: `${panelMeta.title || 'Unknown'}|${section || 'none'}|${field}`,
        icon: panelMeta.icon,
        iconColor: panelMeta.iconColor,
        displayText,
        panelTitle: panelMeta.title,
        section,
        field
      }
    },
    // Read currently invalid form inputs from the DOM and convert them into
    // stable, deduplicated dialog entries.
    collectInvalidFieldEntries(scopeElement = null, panelMeta = null) {
      const root = scopeElement && scopeElement.querySelectorAll ? scopeElement : this.$el
      if (!root || !root.querySelectorAll) return []
      const allPanels = this.$el?.querySelectorAll ? Array.from(this.$el.querySelectorAll('.v-expansion-panel')) : []

      const selectors = '.v-input.v-input--error, .v-field.v-field--error'
      const nodes = Array.from(root.querySelectorAll(selectors))
      const entries = []
      const seen = new Set()

      nodes.forEach((node) => {
        const inputRoot = node.classList.contains('v-input') ? node : node.closest('.v-input')
        let labelText = ''

        if (inputRoot) {
          const explicitLabel = inputRoot.querySelector('label, .v-label, .v-field-label')
          if (explicitLabel && explicitLabel.textContent) {
            labelText = explicitLabel.textContent.trim()
          }
        }

        if (!labelText) {
          const fallback = node.querySelector('label, .v-label, .v-field-label')
          if (fallback && fallback.textContent) {
            labelText = fallback.textContent.trim()
          }
        }

        if (!labelText) return

        // Remove trailing required marker (*) to keep labels clean.
        const normalized = labelText.replace(/\s*\*\s*$/, '').trim()
        if (!normalized) return

        // When panelMeta is not provided, infer it from the closest expansion panel.
        const inferredPanelNode = (inputRoot || node).closest?.('.v-expansion-panel')
        const inferredPanelIndex = inferredPanelNode ? allPanels.indexOf(inferredPanelNode) : -1
        const effectivePanelMeta = panelMeta || (inferredPanelIndex >= 0
          ? this.getPanelMetaByIndex(inferredPanelIndex)
          : { title: '', icon: 'mdi-alert-circle', iconColor: 'warning' })

        const section = this.inferSectionFromNode(inputRoot || node, effectivePanelMeta?.title || '')
        const entry = this.toDialogFieldEntry(normalized, {
          panelTitle: effectivePanelMeta?.title || '',
          section
        })

        if (seen.has(entry.key)) return
        seen.add(entry.key)
        entries.push(entry)
      })

      return entries
    },
    parseValidationResult(result) {
      return typeof result === 'boolean' ? result : !!result?.valid
    },
    // Validate the form panel by panel so hidden panel fields are also checked.
    // As we iterate panels, we collect invalid fields with panel metadata.
    async validateAllPanels(formRef) {
      const invalidFieldMap = new Map()

      // Run Vuetify validation for field-level feedback, then check contributor
      // requirements from the model as well so unmounted fields cannot bypass submit.
      const singleResult = await formRef.validate()
      const isValid = this.parseValidationResult(singleResult)
      this.collectInvalidFieldEntries().forEach(entry => invalidFieldMap.set(entry.key, entry))

      const requiredContributorFields = [
        ['firstname', 'First Name'],
        ['lastname', 'Last Name'],
        ['type', 'Role']
      ]
      ;(this.formData.contributors || []).forEach((contributor, index) => {
        if (!this.isContributorFilled(contributor)) return
        requiredContributorFields.forEach(([field, label]) => {
          if (this.hasContributorValue(contributor[field])) return
          const entry = this.toDialogFieldEntry(`Contributor ${index + 1} ${label}`)
          invalidFieldMap.set(entry.key, entry)
        })
      })

      if (isValid && invalidFieldMap.size === 0) {
        return { isValid: true, invalidFields: [] }
      }

      // Safety fallback: if the UI has no field-level errors rendered, keep one generic message.
      if (invalidFieldMap.size === 0) {
        invalidFieldMap.set('generic-invalid', this.toDialogFieldEntry('One or more fields are invalid'))
      }

      return { isValid: false, invalidFields: Array.from(invalidFieldMap.values()) }
    },
    // One entry point to open the popup. It also normalizes legacy string fields
    // into the new object format expected by the template.
    showValidationIssuesDialog(fields, title = 'Form Validation Issues', message = 'Please correct the following fields before submitting:') {
      this.validationDialogTitle = title
      this.validationDialogMessage = message
      this.missingFields = Array.isArray(fields)
        ? fields.map((field) => {
          if (field && typeof field === 'object' && field.displayText) return field
          return this.toDialogFieldEntry(field)
        })
        : []
      this.showMissingFieldsDialog = true
    },
    // Return true when at least one validation issue belongs to the given panel.
    // Used to display the red "->missing field(s)" marker near panel titles.
    isPanelMarkedMissing(panelTitle) {
      if (!panelTitle || !Array.isArray(this.missingFields)) return false
      return this.missingFields.some((field) => {
        if (!field) return false
        if (typeof field === 'string') {
          return field.includes(`${panelTitle}:`) || field.includes(`${panelTitle} - `)
        }
        return field.panelTitle === panelTitle
      })
    },
    formatToYMD(val) {
      if (!val) return val
      if (typeof val === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(val)) return val
      let d = val
      if (typeof d === 'string') d = new Date(d)
      if (!(d instanceof Date)) d = new Date(d)
      if (isNaN(d.getTime())) return val
      const yyyy = d.getFullYear()
      const mm = String(d.getMonth() + 1).padStart(2, '0')
      const dd = String(d.getDate()).padStart(2, '0')
      return `${yyyy}-${mm}-${dd}`
    },
    confirmReset() {
      this.resetForm()
      this.showResetDialog = false
    },
    resetForm() {
      location.reload()
    },
    async submitDataset() {
      if (this.verifyingSubmission || this.submitting) return
      this.verifyingSubmission = true
      try {
        await this.submitVerifiedDataset()
      } finally {
        this.verifyingSubmission = false
      }
    },
    async submitVerifiedDataset() {
      clearTimeout(this._checkTitleTimer)
      clearTimeout(this._checkFilesTimer)
      const title = this.formData.title
      const fileKey = this.fileCheckKey()
      const keywordsKey = JSON.stringify(this.formData.keywords || [])
      const titleSequence = ++this.titleCheckSequence
      const fileSequence = ++this.fileCheckSequence
      const [titleChecked, filesChecked, checks] = await Promise.all([
        this.verifyTitle(title, titleSequence),
        this.verifyFiles(fileSequence),
        this.checkAllKeywordsOnLoad()
      ])
      if (!titleChecked || !filesChecked || title !== this.formData.title || fileKey !== this.fileCheckKey() ||
          titleSequence !== this.titleCheckSequence || fileSequence !== this.fileCheckSequence ||
          keywordsKey !== JSON.stringify(this.formData.keywords || []) || checks.some(result => result === null || result.failed)) {
        this.snackbar.trigger({ message: 'Verification did not complete for the current title, keywords and files. Please submit again.', color: 'warning', icon: 'mdi-alert' })
        return
      }
      if (this.titleDuplicateMessage) {
        this.snackbar.trigger({ message: 'Cannot submit: title is already used by another dataset.', color: 'error', icon: 'mdi-alert' })
        return
      }
      // Step 1: keywords must be resolved first
      const pending = Object.values(this.keywordCheckResults || {})
        .some(r => r?.needsConfirmation && !r?.confirmed)

      if (pending) {
        this.keywordConfirmIndexes = Object.entries(this.keywordCheckResults)
          .filter(([, r]) => r?.needsConfirmation && !r?.confirmed)
          .map(([idx]) => Number(idx))
        this.keywordConfirmDialog = true
        return
      }

      // Step 2: only after keywords are clear, check file duplicates
      if (this.fileDuplicateMessages && Object.keys(this.fileDuplicateMessages).length > 0 &&
          (!this.fileDuplicatesConfirmed || this.confirmedFileCheckKey !== this.checkedFileConfirmationKey)) {
        this.fileDuplicateDialog = true
        return
      }
      // Step 3: both gates cleared — proceed with the actual submission
      const validations = this._df.createValidationComputed({ value: this.formData })
      const payload = this.prepareFormForSubmit(this.formData)
      const baselinePayload = this.oldDatasetValues ? this.prepareFormForSubmit(this.oldDatasetValues) : this.oldDatasetValues
      const hasDraftIdentifier = !!(
        this.formData?.draftId ||
        this.formData?.id ||
        this.formData?.draftDoi ||
        payload?.draftId ||
        payload?.id ||
        payload?.draftDoi
      )
      const shouldSubmitAsDraft = this.file_workflow === 'addData'
        ? hasDraftIdentifier
        : !!this.formData.draft

      this.startUpload('submit')
      try {
        await this._df.submitDataset(payload, {
          onUploadProgress: (p) => { this.uploadProgress = p },
          getMissingFields: this._df.getMissingRequiredFields,
          showMissingDialog: (fields) => {
            const panelAwareFields = Array.isArray(fields)
              ? fields.map(field => this.toDialogFieldEntry(field))
              : []
            this.showValidationIssuesDialog(panelAwareFields, 'Missing Required Fields', 'Please fill in the following required fields:')
          },
          validateForm: async () => {
            const formRef = this.$refs.form || this.form
            if (!formRef?.validate) {
              this.snackbar.trigger({
                message: 'Form validation is unavailable. Please reload the page.',
                color: 'error',
                icon: 'mdi-alert'
              })
              return false
            }

            const { isValid, invalidFields } = await this.validateAllPanels(formRef)
            if (title !== this.formData.title || fileKey !== this.fileCheckKey() ||
                titleSequence !== this.titleCheckSequence || fileSequence !== this.fileCheckSequence ||
                keywordsKey !== JSON.stringify(this.formData.keywords || [])) {
              this.snackbar.trigger({ message: 'Title, keywords or files changed during validation. Please submit again.', color: 'warning', icon: 'mdi-alert' })
              return false
            }
            if (!isValid) {
              this.showValidationIssuesDialog(
                invalidFields.length > 0 ? invalidFields : [this.toDialogFieldEntry('One or more fields are invalid')],
                'Invalid Field Values',
                'Please correct the following invalid fields before submitting:'
              )
            }
            return isValid
          },
          setSubmitting: (val) => { this.submitting = val },
          setLastResponse: (response) => { this.lastDatasetResponse = response },
          setDuplicateId: (id) => { this.duplicateDatasetId = id },
          setTitleDuplicate: (msg) => { this.titleDuplicateMessage = msg || '' },
          setFileDuplicate: (map) => { this.fileDuplicateMessages = map || {} },
          navigateToDataset: (doi) => this.router.push({ path: `/data/show/${doi}` }),
          validMethodologyKeywords: validations.validMethodologyKeywords?.value,
          validMethodologyAcronyms: validations.validMethodologyAcronyms?.value,
          validScientificDomains: (payload.scientificDomains || []).filter(d => d !== null && d !== undefined),
          validMeasurements: validations.validMeasurements?.value,
          validSamplingPoints: validations.validSamplingPoints?.value
        }, this.file_workflow === 'addData', baselinePayload, shouldSubmitAsDraft)
      } finally {
        this.endUpload()
      }

      // Reset gates for a possible next submit attempt (e.g. after a server-side rejection)
      this.fileDuplicatesConfirmed = false
    }
  },

  async mounted() {
    document.addEventListener('click', this.handleDocumentClick)
    // Initialize hasDraftCreated flag for existing drafts in modify mode
    if (this.file_workflow === 'modifyData' && this.formData.draftDoi) {
      this.hasDraftCreated = true
    }
    this.buildTree('institutions').then(res => { this.institutionsTree = res }).catch(e => { console.error('Failed to build institutions tree', e) })
    this.buildTree('funders').then(res => { this.fundersTree = res }).catch(e => { console.error('Failed to build funders tree', e) })
    this.buildTree('publishers').then(res => { this.publisherTree = res }).catch(e => { console.error('Failed to build publishers tree', e) })
    try {
      const response = await api.get('/api/category/all')
      if (response?.data?.categories) {
        this.scientificDomains = response.data.categories
        const normalizedScientificDomains = this.normalizeScientificDomains(this.formData.scientificDomains)
        this.formData.scientificDomains = normalizedScientificDomains
        if (this.oldDatasetValues && Array.isArray(this.oldDatasetValues.scientificDomains)) {
          this.oldDatasetValues.scientificDomains = [...normalizedScientificDomains]
        }
      } else {
        console.error('Failed to fetch scientific domains list')
      }
    } catch (e) {
      console.error('Failed to fetch scientific domains list', e)
    }
  },

  beforeUnmount() {
    document.removeEventListener('click', this.handleDocumentClick)
    // Clear any pending auto-save timers
    if (this._draftAutosaveTimer) {
      clearTimeout(this._draftAutosaveTimer)
    }
  }
}
</script>

<style scoped>
:deep(.v-expansion-panel-title) {
  min-height: 72px;
  font-size: 1.25rem;
}

:deep(.v-field) {
  opacity: 1;
}

.upload-btn { position: relative; overflow: hidden; }

.border-light {
  border: 1px solid rgba(0, 0, 0, 0.12);
}

.bg-light {
  background-color: rgba(0, 0, 0, 0.02);
}

.completion-bar-container {
  width: 120px;
  flex-shrink: 0;
}

.completion-bar {
  border-radius: 4px;
  overflow: hidden;
}

.completion-text {
  font-size: 0.75rem;
  font-weight: 600;
  color: white;
  text-shadow: 0 1px 2px rgba(0, 0, 0, 0.4);
}

.panel-missing-indicator {
  color: #FF5252;
  font-size: 0.8rem;
  font-weight: 700;
  margin-left: 0.5rem;
}

:deep(.is-required .v-field-label) {
  background: linear-gradient(to right, rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity)) 0%, rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity)) calc(100% - 10px), #ff0000 calc(100% - 10px));
  -webkit-background-clip: text;
  -webkit-text-fill-color: transparent;
  background-clip: text;
}

.file-dropzone {
  border: 2px dashed rgba(25, 118, 210, 0.35);
  border-radius: 10px;
  padding: 1.25rem;
  text-align: center;
  cursor: pointer;
  background: rgba(25, 118, 210, 0.04);
  transition: border-color 0.2s ease, background-color 0.2s ease;
}

.file-dropzone:hover,
.file-dropzone:focus-visible,
.file-dropzone--active {
  border-color: rgb(var(--v-theme-primary));
  background: rgba(25, 118, 210, 0.1);
}
</style>
