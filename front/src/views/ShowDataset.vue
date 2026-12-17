<template>
  <v-container fluid class="pa-0">
    <v-card class="dataset-details-card" outlined>
      <div v-if="loading">
        <v-progress-circular indeterminate color="primary"></v-progress-circular>
        <p>Loading dataset information...</p>
      </div>
      <div v-else-if="error">
        <v-alert v-if="error === 'Dataset deleted'" type="warning">The dataset has been deactivated.</v-alert>
        <v-alert v-else type="error">Dataset inaccessible. <p>Please retry later; if the issue persists, contact us with the doi number you are trying to reach.</p></v-alert>
      </div>
      <div v-else>
        <!-- DOI + Access type + review badge + views -->
        <v-row>
          <v-col cols="12" md="3" class="d-flex flex-column align-center justify-start">
            <v-img
            v-if="dataset.reviewed"
              title="dataset was peer reviewed"
              width="150"
              height="40"
              max-width="150"
              max-height="40"
              :src="Rlogo">
            </v-img>
          </v-col>
          <v-col cols="12" md="6" class="d-flex flex-column align-center justify-start">
            <v-chip
              v-if="metadata['accessType']"
              class="access-chip align-center justify-center"
              variant="tonal"
              :color="metadata['accessType'] !== 'Open' ? metadata['accessType'] !== 'Embargoed' ? 'error' : 'warning' : 'success'"
              :title="metadata['accessType'] !== 'Open' ? 'Access to dataset closed' : 'Dataset open access'"
              :prepend-icon="metadata['accessType'] !== 'Open' ? metadata['accessType'] !== 'Embargoed' ? 'mdi-lock' : 'mdi-lock-open' : 'mdi-lock-open-variant'">
              {{ metadata['accessType'] }}
            </v-chip>
          </v-col>
          <v-col cols="12" md="3" class="d-flex flex-column align-center justify-start">
            <v-chip
              class="doi-chip"
              :class="{ 'metadata-changed': isChanged('DOI') }"
              size="small"
              label
              variant="outlined"
              :title="DOI"
              style="cursor:pointer;"
              @click="openDOILink = true">
              <v-img :src="Dlogo" contain width="15" height="15" class="mr-2"/>
              {{ currentDOI }}
            </v-chip>
            <div class="stats-btn stats-btn--static d-flex justify-center pa-0" v-if="!DOI.includes('DRAFT')">
              <span class="stats-btn__content">
                <v-icon size="18">mdi-eye-outline</v-icon>
                <span>{{ views }}</span>
              </span>
              <v-btn @click="shareDialog=true" icon="mdi-share-variant-outline" variant="text" v-if="metadata['accessType'] === 'Open'"></v-btn>
            </div>
          </v-col>
        </v-row>
        
        <!-- title -->
        <v-card variant="flat" class="px-6 mt-2">
          <v-card-title class="text-center dataset-title" :class="{ 'metadata-changed': isChanged('title') }">
          <v-icon class="mr-2">mdi-tag-search-outline</v-icon>
            {{ metadata['title'] || '' }}
          </v-card-title>
          <v-card-subtitle v-if="metadata['subtitle']" class="text-center pa-2" :class="{ 'metadata-changed': isChanged('subtitle') }">
            {{ metadata['subtitle'] }}
          </v-card-subtitle>
          <v-card-text v-if="metadata['description'] || (previousData && previousData['description'])" style="text-align-last: center;" class="text-justify px-15" :class="{ 'metadata-changed': isChanged('description') }">{{ metadata['description'] || '' }}</v-card-text>
        </v-card>
        
        <v-divider dotted ></v-divider>

        <v-card-text>
          <div class="dataset-info">
            <v-row no-gutters>
              <v-col v-if="metadata['project'] || (previousData && previousData['project'])" class="pa-0 ga-0 ma-0">
                <v-card class="pa-0 ma-0" flat>
                  <v-card-title v-if="metadata['project'] || (previousData && previousData['project'])" :class="{ 'metadata-changed': isChanged('project') }">
                    <v-icon size="small">mdi-folder-outline</v-icon>
                    Project
                  </v-card-title>
                  <v-card-text v-if="metadata['project'] || (previousData && previousData['project'])" class="ml-5" :class="{ 'metadata-changed': isChanged('project') }">{{ metadata['project'] || '' }}</v-card-text>
                </v-card>
              </v-col>
              <v-col class="pa-0 ma-0" v-if="version">
                <v-card class="pa-0 ma-0" flat>
                  <v-card-title v-if="version" :class="{ 'metadata-changed': isChanged('version') }">
                    <v-icon size="small">mdi-source-branch</v-icon>
                    Version
                  </v-card-title>
                  <v-card-text v-if="version" class="ml-5"  :class="{ 'metadata-changed': isChanged('version') }" style="cursor: pointer;" @click="askVersionNumber" >{{ version }}</v-card-text>
                </v-card>
              </v-col>
              <v-col class="pa-0 ma-0" v-if="metadata['license'] || (previousData && previousData['license'])">
                <v-card class="pa-0 ma-0" flat>
                  <v-card-title :class="{ 'metadata-changed': isChanged('license') }">
                    <v-icon size="small">mdi-scale-balance</v-icon>
                    License
                  </v-card-title>
                  <v-card-text class="ml-5" :class="{ 'metadata-changed': isChanged('license') }">
                    <v-img
                      width="80"
                      height="35"
                      v-if="metadata['license']"
                      :title="metadata['license']"
                      :src="findLicenseImg(metadata['license'])"
                      @click="openLicenseLink(metadata['license'])"
                      style="cursor: pointer;"
                      class="pt-0 pb-0 mb-0"
                      />
                  </v-card-text>
                </v-card>
              </v-col>
              <v-col class="pa-0 ma-0">
                <v-card variant="outlined">
                  <v-card-text class="pa-3">
                    <div class="d-flex align-center">
                      <v-icon class="mx-1">mdi-calendar</v-icon>
                      <v-divider vertical class="mx-2"></v-divider>
                      <div class="flex-grow-1">
                        <div :class="{ 'metadata-changed': isChanged('date') }">
                          Creation: {{ formattedDate(dataset['date']) }}
                        </div>
                        <v-divider
                          v-if="metadata['embargoDate']"
                          class="my-2"
                          style="border-style: dotted"
                        ></v-divider>
                        <div
                          v-if="metadata['embargoDate']"
                          :class="{ 'metadata-changed': isChanged('embargoDate') }"
                        >
                          Public release: {{ formattedDate(metadata['embargoDate']) }}
                        </div>
                      </div>
                    </div>
                  </v-card-text>
                </v-card>
              </v-col>
            </v-row>

            <v-divider dotted v-if="metadata['citationDoi'] || (previousData && previousData['citationDoi']) || metadata['scientificDomain'] || (previousData && previousData['scientificDomain']) || metadata['keywords'] || (previousData && previousData['keywords'])"></v-divider>

            <v-row no-gutters class="mb-2">
              <v-col v-if="metadata['citationDoi'] || (previousData && previousData['citationDoi'])">
                <v-card class="pa-0 ma-0" flat>
                  <v-card-title v-if="hasCitationDoi" :class="{ 'metadata-changed': isChanged('citationDoi') }">
                    <div class="d-flex align-center">
                      <v-img :src="Dlogo" contain width="25" height="25" max-width="25" class="mr-2"/>
                      Citation DOI
                    </div>
                  </v-card-title>
                  <v-card-text v-if="hasCitationDoi" :class="{ 'metadata-changed': isChanged('citationDoi') }">
                    <v-list v-if="hasCitationDoi" lines="one">
                      <v-list-item  v-for="(doi, index) in visibleItems('citationDoi', citationDoiList)" :key="`citation-doi-${index}`" prepend-icon='mdi-link-variant' @click="openCitationDoi(doi.doi)" style="cursor: pointer;">
                        <v-list-item-title>
                          {{ doi.doi }}
                        </v-list-item-title>
                        <v-list-item-subtitle v-if="doi.title.length>0 && doi.authors.length>0">
                          {{ doi.title }} (by {{ doi.authors }})
                        </v-list-item-subtitle>
                        <v-list-item-subtitle v-else-if="doi.title.length>0">
                          {{ doi.title }}
                        </v-list-item-subtitle>
                        <v-list-item-subtitle v-else-if="doi.authors.length>0">
                          By {{ doi.authors }}
                        </v-list-item-subtitle>
                      </v-list-item>
                    </v-list>
                    <ListToggle :expanded="!!expandedLists.citationDoi" :total="citationDoiList.length" :limit="listLimit" @toggle="toggleList('citationDoi')" />
                  </v-card-text>
                </v-card>
              </v-col>
              <v-col v-if="metadata['scientificDomain'] || (previousData && previousData['scientificDomain'])">
                <v-card class="pa-0 ma-0" flat>
                  <v-card-title v-if="metadata['scientificDomain'] || (previousData && previousData['scientificDomain'])" :class="{ 'metadata-changed': isChanged('scientificDomain') }">
                    <v-icon size="small">mdi-periodic-table</v-icon>
                    Scientific Domain
                  <v-btn v-if="metadata['scientificDomain'] || (previousData && previousData['scientificDomain'])"
                    size="x-small"
                    icon="mdi-help-circle"
                    variant="text"
                    @click="fastsearchInfo = true"
                    class="mr-1"
                  >
                  </v-btn>
                  </v-card-title>
                  <v-card-text v-if="metadata['scientificDomain']" :class="{ 'metadata-changed': isChanged('scientificDomain') }">
                    <v-list v-if="metadata['scientificDomain'] || (previousData && previousData['scientificDomain'])" lines="one">
                      <v-list-item v-for="category in visibleItems('scientificDomain', listOf('scientificDomain'))" :key="category" prepend-icon='mdi-periodic-table' :title="category" @click="searchByCategory(category)" style="cursor: pointer;">
                      </v-list-item>
                    </v-list>
                    <ListToggle :expanded="!!expandedLists.scientificDomain" :total="listOf('scientificDomain').length" :limit="listLimit" @toggle="toggleList('scientificDomain')" />
                  </v-card-text>
                </v-card>
              </v-col>
              <v-col v-if="metadata['keywords'] || (previousData && previousData['keywords'])">
                <v-card class="pa-0 ma-0" flat>
                  <v-card-title v-if="metadata['keywords'] || (previousData && previousData['keywords'])" :class="{ 'metadata-changed': isChanged('keywords') }">
                    <v-icon size="small">mdi-script-text-key-outline</v-icon>
                    Keywords
                  <v-btn
                    size="x-small"
                    icon="mdi-help-circle"
                    variant="text"
                    @click="fastsearchInfo = true"
                    class="mr-1"
                  >
                  </v-btn>
                  </v-card-title>
                  <v-card-text v-if="metadata['keywords']" :class="{ 'metadata-changed': isChanged('keywords') }">
                    <v-list v-if="metadata['keywords'] || (previousData && previousData['keywords'])" lines="one">
                      <v-list-item v-for="keyword in visibleItems('keywords', listOf('keywords'))" :key="keyword"  prepend-icon='mdi-script-text-key-outline' :title="keyword" @click="searchByKeyword(keyword)" style="cursor: pointer;">
                      </v-list-item>
                    </v-list>
                    <ListToggle :expanded="!!expandedLists.keywords" :total="listOf('keywords').length" :limit="listLimit" @toggle="toggleList('keywords')" />
                  </v-card-text>
                </v-card>
              </v-col>
            </v-row>      
            
            <v-expansion-panels ref="leftExpansionPanelsRef" v-model="openPanelLeft" variant="popout">
              <v-expansion-panel v-if="(metadata['author'] && metadata['author'].length > 0) || (metadata['contributors'] && metadata['contributors'].length > 0) || (metadata['institutions'] && metadata['institutions'].length > 0) || (metadata['fundings'] && metadata['fundings'].length > 0) || (metadata['publisher']) || (previousData && ((previousData['author'] && previousData['author'].length > 0) || (previousData['contributors'] && previousData['contributors'].length > 0) || (previousData['institutions'] && previousData['institutions'].length > 0) || (previousData['fundings'] && previousData['fundings'].length > 0) || previousData['publisher']))">
                <v-expansion-panel-title :class="{ 'metadata-changed': isChanged('author') || isChanged('contributors') || isChanged('institutions') || isChanged('fundings') || isChanged('publisher') }">
                  <h1 class="text-h5">Contributors</h1>
                </v-expansion-panel-title>
                <v-expansion-panel-text>
                  <v-row>
                    <!-- Left column -->
                    <v-col cols="12" md="6">
                      <v-card variant="outlined" class="h-100">
                        <v-card-title :class="{ 'metadata-changed': isChanged('author') }">Authors</v-card-title>
                        <v-card-text>
                          <v-list two-line>
                            <v-list-item  v-for="(author, index) in visibleItems('author', listOf('author'))" prepend-icon="mdi-account" :key="index" :class="{ 'metadata-changed': isChanged('author') }">
                              <v-list-item-title>
                                <a v-if="author.id" :href=" '/author/' + author.id">{{ author.firstname + ' ' + author.lastname }}</a>
                                <span v-else>{{ author.firstname + ' ' + author.lastname }}</span>
                              </v-list-item-title>
                              <v-list-item-subtitle v-if="author.orcid">
                                <span style="display:inline-flex; align-items:center; gap:8px;">
                                  <span>{{ author.orcid }}</span>
                                  <a :href="'https://orcid.org/' + author.orcid" target="_blank" rel="noopener">
                                    <v-img :src="Ologo" contain width="18" height="18" />
                                  </a>
                                </span>
                              </v-list-item-subtitle>
                              <v-list-item-subtitle v-if="author.institution" class="mt-1">
                                <span>{{ author.institution.name }}</span>
                              </v-list-item-subtitle>
                            </v-list-item>
                          </v-list>
                          <ListToggle :expanded="!!expandedLists.author" :total="listOf('author').length" :limit="listLimit" @toggle="toggleList('author')" />
                        </v-card-text>

                        <template v-if="(metadata['contributors'] && metadata['contributors'].length > 0) || (previousData && previousData['contributors'] && previousData['contributors'].length > 0)">
                          <v-divider variant="dotted"></v-divider>
                          <v-card-title :class="{ 'metadata-changed': isChanged('contributors') }">Other contributors</v-card-title>
                          <v-card-text :class="{ 'metadata-changed': isChanged('contributors') }">
                            <v-list>
                              <v-list-item v-for="(contributor, index) in visibleItems('contributors', listOf('contributors'))" :key="index" prepend-icon="mdi-account">
                                <v-list-item-title>
                                  <a v-if="contributor.id" :href="'/author/' + contributor.id">{{ [contributor.firstname, contributor.lastname].filter(Boolean).join(' ') }}</a>
                                  <span v-else>{{ [contributor.firstname, contributor.lastname].filter(Boolean).join(' ') }}</span>
                                </v-list-item-title>
                                <v-list-item-subtitle v-if="contributor.orcid">
                                  <a :href="'https://orcid.org/' + contributor.orcid" target="_blank" rel="noopener">{{ contributor.orcid }}</a>
                                </v-list-item-subtitle>
                                <v-list-item-subtitle v-if="contributor.type">{{ contributor.type.join(', ') }}</v-list-item-subtitle>
                                <v-list-item-subtitle v-if="contributor.institution?.name">{{ contributor.institution.name }}</v-list-item-subtitle>
                              </v-list-item>
                            </v-list>
                            <ListToggle :expanded="!!expandedLists.contributors" :total="listOf('contributors').length" :limit="listLimit" @toggle="toggleList('contributors')" />
                          </v-card-text>
                        </template>
                      </v-card>
                    </v-col>

                    <!-- Right column -->
                    <v-col cols="12" md="6">
                      <v-card variant="outlined" class="h-100">
                        <template v-if="(metadata['institutions'] && metadata['institutions'].length > 0) || (previousData && previousData['institutions'] && previousData['institutions'].length > 0)">
                          <v-card-title :class="{ 'metadata-changed': isChanged('institutions') }">Institutions</v-card-title>
                          <v-card-text>
                            <v-list lines="one">
                              <v-list-item v-for="(institution, index) in visibleItems('institutions', listOf('institutions'))" :key="index" prepend-icon="mdi-office-building" :title="institution.name" :class="{ 'metadata-changed': isChanged('institutions') }">
                                <v-list-item-subtitle v-if="institution.ror">
                                  <a :href="institution.ror" target="_blank" rel="noopener">{{ institution.ror }}</a>
                                </v-list-item-subtitle>
                              </v-list-item>
                            </v-list>
                            <ListToggle :expanded="!!expandedLists.institutions" :total="listOf('institutions').length" :limit="listLimit" @toggle="toggleList('institutions')" />
                          </v-card-text>
                        </template>

                        <template v-if="(metadata['fundings'] && metadata['fundings'].length > 0) || (previousData && previousData['fundings'] && previousData['fundings'].length > 0)">
                          <v-divider variant="dotted"></v-divider>
                          <v-card-title :class="{ 'metadata-changed': isChanged('fundings') }">Fundings</v-card-title>
                          <v-card-text>
                            <v-list lines="one">
                              <v-list-item v-for="(funding, index) in visibleItems('fundings', listOf('fundings'))" :key="index" prepend-icon="mdi-currency-usd" :title="funding.name">
                                <v-list-item-subtitle v-if="funding.ror">
                                  <a :href="funding.ror" target="_blank" rel="noopener">{{ funding.ror }}</a>
                                </v-list-item-subtitle>
                              </v-list-item>
                            </v-list>
                            <ListToggle :expanded="!!expandedLists.fundings" :total="listOf('fundings').length" :limit="listLimit" @toggle="toggleList('fundings')" />
                          </v-card-text>
                        </template>

                        <template v-if="metadata['publisher'] || (previousData && previousData['publisher'])">
                          <v-divider variant="dotted"></v-divider>
                          <v-card-title :class="{ 'metadata-changed': isChanged('publisher') }">Publisher</v-card-title>
                          <v-card-text class="ml-5">
                            {{ metadata['publisher']?.name || '' }}
                            <p><a :href="metadata['publisher']?.ror" target="_blank" rel="noopener">{{ metadata['publisher']?.ror || '' }}</a></p>
                          </v-card-text>
                        </template>
                      </v-card>
                    </v-col>
                  </v-row>
                </v-expansion-panel-text>
              </v-expansion-panel>
              <v-expansion-panel v-if="metadata['samples'] || metadata['sampleType'] || metadata['methodology'] || metadata['acronyms'] || metadata['identifiers'] || metadata['additionalFields'] || metadata['nameSamplingPoints'] || (previousData && (previousData['samples'])) || (previousData && (previousData['sampleType']|| previousData['methodology'] || previousData['acronyms'] || previousData['identifiers'] || previousData['additionalFields'] || previousData['nameSamplingPoints']))">
                <v-expansion-panel-title :class="{ 'metadata-changed': isChanged('samples') || isChanged('methodology') || isChanged('acronyms') || isChanged('identifiers') || isChanged('additionalFields') || isChanged('license') || isChanged('nameSamplingPoints') || isChanged('sampleType') }">
                  <h1 class="text-h5">Details</h1>
                </v-expansion-panel-title>
                <v-expansion-panel-text>
                  <v-row>
                    <!-- Left column -->
                    <v-col v-if="hasLeftContent" cols="12" :md="hasRightContent ? 6 : 12">
                      <v-card variant="outlined" class="h-100">
                        <template v-if="metadata['samples'] || (previousData && previousData['samples'])">
                          <v-card-title :class="{ 'metadata-changed': isChanged('samples') }">Sample dates</v-card-title>
                          <v-card-text>
                            <v-list lines="one">
                              <v-list-item v-for="(sample, index) in visibleItems('samples', listOf('samples'))" :key="index" prepend-icon="mdi-clipboard-text-clock" :title="sample.sampleDate ? sample.sampleDate : (sample.sampleStartDate + ' to ' + sample.sampleEndDate)"></v-list-item>
                            </v-list>
                            <ListToggle :expanded="!!expandedLists.samples" :total="listOf('samples').length" :limit="listLimit" @toggle="toggleList('samples')" />
                          </v-card-text>
                          <v-divider variant="dotted"></v-divider>
                        </template>

                        <template v-if="metadata['nameSamplingPoints'] || (previousData && previousData['nameSamplingPoints'])">
                          <v-card-title :class="{ 'metadata-changed': isChanged('nameSamplingPoints') }">Sampling points without coordinates</v-card-title>
                          <v-card-text :class="{ 'metadata-changed': isChanged('nameSamplingPoints') }">
                            <v-list lines="one">
                              <v-list-item v-for="(sample, index) in visibleItems('nameSamplingPoints', listOf('nameSamplingPoints'))" :key="index" prepend-icon="mdi-map-marker" :title="sample.name" :subtitle="sample.description"></v-list-item>
                            </v-list>
                            <ListToggle :expanded="!!expandedLists.nameSamplingPoints" :total="listOf('nameSamplingPoints').length" :limit="listLimit" @toggle="toggleList('nameSamplingPoints')" />
                          </v-card-text>
                          <v-divider variant="dotted"></v-divider>
                        </template>

                        <template v-if="metadata['sampleType'] || (previousData && previousData['sampleType'])">
                          <v-card-title :class="{ 'metadata-changed': isChanged('sampleType') }">Sample types</v-card-title>
                          <v-card-text>
                            <v-list lines="one">
                              <v-list-item v-for="(sample, index) in visibleItems('sampleType', listOf('sampleType'))" :key="index" prepend-icon="mdi-clipboard-text-clock" :title="sample"></v-list-item>
                            </v-list>
                            <ListToggle :expanded="!!expandedLists.sampleType" :total="listOf('sampleType').length" :limit="listLimit" @toggle="toggleList('sampleType')" />
                          </v-card-text>
                          <v-divider variant="dotted"></v-divider>
                        </template>

                        <template v-if="metadata['methodology'] || (previousData && previousData['methodology'])">
                          <v-card-title :class="{ 'metadata-changed': isChanged('methodology') }">Methodology</v-card-title>
                          <v-card-text>
                            <v-list lines="one">
                              <v-list-item v-for="(method, index) in visibleItems('methodology', listOf('methodology'))" :key="index" prepend-icon="mdi-cog" :title="method.keyword" :subtitle="method.description"></v-list-item>
                            </v-list>
                            <ListToggle :expanded="!!expandedLists.methodology" :total="listOf('methodology').length" :limit="listLimit" @toggle="toggleList('methodology')" />
                          </v-card-text>
                        </template>
                      </v-card>
                    </v-col>

                    <!-- Right column -->
                    <v-col v-if="hasRightContent" cols="12" :md="hasLeftContent ? 6 : 12">
                      <v-card variant="outlined" class="h-100">
                        <template v-if="metadata['acronyms'] || (previousData && previousData['acronyms'])">
                          <v-card-title :class="{ 'metadata-changed': isChanged('acronyms') }">Acronyms</v-card-title>
                          <v-card-text>
                            <v-list lines="one">
                              <v-list-item v-for="(acronym, index) in visibleItems('acronyms', listOf('acronyms'))" :key="index" prepend-icon="mdi-format-letter-case" :title="acronym.acronym" :subtitle="acronym.description"></v-list-item>
                            </v-list>
                            <ListToggle :expanded="!!expandedLists.acronyms" :total="listOf('acronyms').length" :limit="listLimit" @toggle="toggleList('acronyms')" />
                          </v-card-text>
                          <v-divider variant="dotted"></v-divider>
                        </template>

                        <template v-if="metadata['identifiers'] || (previousData && previousData['identifiers'])">
                          <v-card-title :class="{ 'metadata-changed': isChanged('identifiers') }">Identifiers</v-card-title>
                          <v-card-text>
                            <v-list lines="one">
                              <v-list-item v-for="(identifier, index) in visibleItems('identifiers', listOf('identifiers'))" :key="index" prepend-icon="mdi-tag" :title="identifier.type" :subtitle="identifier.value"></v-list-item>
                            </v-list>
                            <ListToggle :expanded="!!expandedLists.identifiers" :total="listOf('identifiers').length" :limit="listLimit" @toggle="toggleList('identifiers')" />
                          </v-card-text>
                          <v-divider variant="dotted" v-if="metadata['additionalFields'] || (previousData && previousData['additionalFields'])"></v-divider>
                        </template>

                        <div v-for="(field, index) in (metadata['additionalFields'] || (previousData && previousData['additionalFields']) || [])" :key="index">
                          <v-card-title :class="{ 'metadata-changed': isChanged(field.name) }">{{ field.name }}</v-card-title>
                          <v-card-text>
                            <p>{{ field.value }}</p>
                          </v-card-text>
                          <v-divider variant="dotted"></v-divider>
                        </div>
                      </v-card>
                    </v-col>
                  </v-row>
                </v-expansion-panel-text>
              </v-expansion-panel>
              <v-divider class="mt-2 mb-2" v-if="(metadata['measurements'] || (previousData && previousData['measurements'])) || (metadata['sampling points'] || (previousData && previousData['sampling points'])) || (files && files.length > 0)" opacity="0%"></v-divider>
              <v-expansion-panel v-if="files && files.length > 0">
                  <v-expansion-panel-title :class="{ 'metadata-changed': isChanged('files') }">
                    <h1 class="text-h5">Files</h1>
                  </v-expansion-panel-title>
                  <v-expansion-panel-text>
                    <v-card v-for="(file, idx) in files" :key="file.name" :value="file.name" variant="text">
                      <v-divider></v-divider>
                      <v-card-title class="d-flex align-center ga-2">
                        <v-progress-linear
                          v-if="fileStatus[file.name]"
                          :indeterminate="fileStatus[file.name].pct == null"
                          :model-value="fileStatus[file.name].pct || 0"
                          color="#F39200" height="3" />
                        <span class="ml-1" @click.stop="downloadFile(file)" style="cursor: pointer;">{{ file.name }}</span>
                        <div class="file-actions" style="margin-left:auto; display:inline-flex; align-items:right; gap:12px;">
                          <v-icon size="18" v-if="visualitionPossible(file)" @click.stop="openPreviewDialog(file)">mdi-eye-outline</v-icon>
                          <v-icon v-else size="18" color="secondary" title="Preview not available for this file type">mdi-eye-off-outline</v-icon>
                          <template v-if="fileStatus[file.name]">
                            <span v-if="fileStatus[file.name].pct != null" class="text-caption">{{ fileStatus[file.name].pct }}%</span>
                            <v-progress-circular
                              :indeterminate="fileStatus[file.name].pct == null"
                              :model-value="fileStatus[file.name].pct || 0"
                              size="18" width="2" />
                          </template>
                          <v-icon v-else size="18" @click.stop="downloadFile(file)">mdi-download-outline</v-icon>
                        </div>
                      </v-card-title>
                      <v-card-subtitle><div style="margin-left:12px; display:inline-flex; align-items:center;">
                        <v-icon icon="mdi-download-outline" size="18" class="mr-1"></v-icon>
                        <span>{{ currentFileDownloadCount(file) }}</span>
                        <span class="ml-2"> | </span>
                        <strong style="margin-right:6px" class="ml-2">Hash:</strong>
                        <template v-if="file">
                          <span v-if="file.hash">{{ file.hash }}</span>
                          <span v-else-if="hashing[file.name] != null" class="text-muted">Computing… {{ hashing[file.name] }}%</span>
                          <span v-else class="text-muted">Not available</span>
                        </template>
                        <span v-else class="text-muted">No file selected</span>
                      </div>
                    </v-card-subtitle>
                    <v-spacer></v-spacer>
                    </v-card>
                  </v-expansion-panel-text>
              </v-expansion-panel>
              <v-expansion-panel v-if="metadata['measurements']">
                  <v-expansion-panel-title :class="{ 'metadata-changed': isChanged('measurements') }">
                    <h1 class="text-h5">Measurements</h1>
                  </v-expansion-panel-title>
                  <v-expansion-panel-text>
                    <v-card-text>
                      <v-card variant="outlined" class="mb-3">
                      <v-data-table-virtual
                        :headers="[
                          { title: 'Nature', value: 'nature', sortable: true },
                          { title: 'Abbreviation', value: 'abbreviation' },
                          { title: 'Unit', value: 'unit' },
                        ]"
                        fixed-header
                        :items="metadata['measurements']"
                        variant="outlined"
                      >
                      </v-data-table-virtual>
                      </v-card>
                    </v-card-text>
                  </v-expansion-panel-text>
              </v-expansion-panel>
              <v-expansion-panel v-if="metadata['sampling points']" @click="renderMap">
                <v-expansion-panel-title :class="{ 'metadata-changed': isChanged('sampling points') }">
                  <h1 class="text-h5">Sampling Points Map</h1>
                </v-expansion-panel-title>
                <v-expansion-panel-text>
                  <v-card-text>
                    <div id="map-container" ref="mapContainer" @click.stop style="width: 100%; height: 500px; border-radius: 4px; margin-bottom: 16px;"></div>
                    <p style="font-size: 12px; color: #424242; text-align: center;">Click on map points to view sampling point details</p>
                    <p style="font-size: 12px; color: #424242; text-align: center;">Use the scroll wheel to zoom in/out and click and drag to move around.</p>          
                  </v-card-text>
                </v-expansion-panel-text>
              </v-expansion-panel>
            </v-expansion-panels>
          </div>
        </v-card-text>

        <v-card-actions v-if="lastversion && (isAuthor || isAdmin || isReviewer) && !error">
          <v-row>
            <v-col cols="12" md="3" class="dataset-action-col">
              <v-btn 
                @click="askVersionNumber" 
                color="primary" 
                variant="tonal" 
                class="dataset-action-btn"
                width="100%"
                prepend-icon="mdi-history">
                <span class="dataset-action-btn__label">Search other versions</span>
              </v-btn>
            </v-col>
            <v-col cols="12" md="3" class="dataset-action-col">
              <v-btn 
                @click="manageDatasetDialog=true" 
                color="primary" 
                variant="tonal" 
                class="dataset-action-btn"
                width="100%" 
                prepend-icon="mdi-ballot-outline"
                v-if="lastversion && (isAuthor || isAdmin || (isReviewer && dataset && !dataset.reviewed))">
                <span class="dataset-action-btn__label">Manage dataset</span>
              </v-btn>
            </v-col>
            <v-col cols="12" md="3" class="dataset-action-col">
            <div style="width:100%">
              <v-btn @click="downloadZIP" :disabled="zipLoading" prepend-icon="mdi-folder-zip-outline"
                    color="#F39200" variant="outlined" class="dataset-action-btn" width="100%" v-if="files && files.length > 0 && (metadata['accessType'] === 'Open' || isAdmin || isAuthor || isReviewer || isAuthorized)">
                <span class="dataset-action-btn__label">
                  <template v-if="zipLoading">
                    {{ zipPhase === 'compressing' ? 'Creating ZIP…' : 'Downloading…' }} {{ zipProgress }}%
                  </template>
                  <template v-else>download files as ZIP</template>
                </span>
              </v-btn>
              <v-progress-linear v-if="zipLoading" :model-value="zipProgress" color="#F39200" height="4" class="mt-1" />
            </div>
            </v-col>
            <v-col cols="12" md="3" class="dataset-action-col">
              <v-btn 
                color="#F39200" 
                variant="outlined" 
                @click="metadownloadDialog = true" 
                class="dataset-action-btn"
                width="100%"
                prepend-icon="mdi-download">
                <span class="dataset-action-btn__label">Download metadata</span>
              </v-btn>
            </v-col>
          </v-row>
        </v-card-actions>
        <v-card-actions v-else-if="lastversion && (metadata['accessType'] != 'Open' && !isAuthorized ) && !error">
          <v-row>
            <v-col cols="12" md="3" class="dataset-action-col">
              <v-btn 
                @click="askVersionNumber" 
                color="primary" 
                variant="tonal" 
                class="dataset-action-btn"
                width="100%"
                prepend-icon="mdi-history">
                <span class="dataset-action-btn__label">Search other versions</span>
              </v-btn>
            </v-col>
            <v-col cols="12" md="3" class="dataset-action-col">
              <v-btn v-if="metadata['accessType'] !== 'Open' && !DOI.includes('DRAFT') && !isAuthorized && !isAdmin && !isAuthor && !isReviewer"
                variant = "tonal"
                prepend-icon="mdi-lock-open-alert"
                color="primary"
                class="dataset-action-btn"
                width="100%"
                @click="openAccessDialog = true">
                <span class="dataset-action-btn__label">Request Access</span>
              </v-btn>
            </v-col>
            <v-col cols="12" md="3" class="dataset-action-col">
              <div style="width:100%">
                <v-btn @click="downloadZIP" :disabled="zipLoading" prepend-icon="mdi-folder-zip-outline"
                      color="#F39200" variant="tonal" class="dataset-action-btn" width="100%" v-if="files && files.length > 0 && (metadata['accessType'] === 'Open' || isAdmin || isAuthor || isReviewer || isAuthorized)">
                  <span class="dataset-action-btn__label">
                    <template v-if="zipLoading">
                      {{ zipPhase === 'compressing' ? 'Creating ZIP…' : 'Downloading…' }} {{ zipProgress }}%
                    </template>
                    <template v-else>download files as ZIP</template>
                  </span>
                </v-btn>
                <v-progress-linear v-if="zipLoading" :model-value="zipProgress" color="#F39200" height="4" class="mt-1" />
              </div>
            </v-col>
            <v-col cols="12" md="3" class="dataset-action-col">
              <v-btn 
                @click="metadownloadDialog = true" 
                prepend-icon="mdi-download" 
                color="#F39200" 
                variant="tonal" 
                class="dataset-action-btn"
                width="100%">
                <span class="dataset-action-btn__label">Download metadata</span>
              </v-btn>
            </v-col>
          </v-row>
        </v-card-actions>
        <v-card-actions v-else-if="!error">
          <v-row>
            <v-col cols="12" md="4" class="dataset-action-col">
              <v-btn 
                @click="askVersionNumber" 
                color="primary" 
                variant="tonal" 
                class="dataset-action-btn"
                width="100%"
                prepend-icon="mdi-history">
                <span class="dataset-action-btn__label">Search other versions</span>
              </v-btn>
            </v-col>
            <v-col cols="12" md="4" class="dataset-action-col">
              <div style="width:100%">
                <v-btn @click="downloadZIP" :disabled="zipLoading" prepend-icon="mdi-folder-zip-outline"
                      color="#F39200" variant="tonal" class="dataset-action-btn" width="100%" v-if="files && files.length > 0 && (metadata['accessType'] === 'Open' || isAdmin || isAuthor || isReviewer || isAuthorized)">
                  <span class="dataset-action-btn__label">
                    <template v-if="zipLoading">
                      {{ zipPhase === 'compressing' ? 'Creating ZIP…' : 'Downloading…' }} {{ zipProgress }}%
                    </template>
                    <template v-else>download files as ZIP</template>
                  </span>
                </v-btn>
                <v-progress-linear v-if="zipLoading" :model-value="zipProgress" color="#F39200" height="4" class="mt-1" />
              </div>
            </v-col>
            <v-col cols="12" md="4" class="dataset-action-col">
              <v-btn 
                @click="metadownloadDialog = true" 
                prepend-icon="mdi-download" 
                color="#F39200" 
                variant="tonal" 
                class="dataset-action-btn"
                width="100%">
                <span class="dataset-action-btn__label">Download metadata</span>
              </v-btn>
            </v-col>
          </v-row>
        </v-card-actions>
      </div>
    </v-card>

    <v-spacer class="mb-2"></v-spacer>

    <!-- other datasets-->
    <v-card variant="outlined" v-if="similarDatasets && similarDatasets.length > 0">
      <v-card-title variant="text">
        <v-icon>mdi-content-copy</v-icon>
        Other datasets you might be interested in
      </v-card-title>
      <v-spacer class="mb-2"></v-spacer>
      <v-card-text>
        <v-row class="ml-2" width="100%">
          <v-col v-for="(dataset, index) in similarDatasets" :key="index" cols="12" md="2">
            <v-card color="belvedere" variant="flat" @click="$router.push({ path: `/data/show/${dataset.doi}` })" style="cursor: pointer;" height="200">
              <v-card-title>{{ dataset.title }}</v-card-title>
              <v-card-subtitle>{{ dataset.subtitle }}</v-card-subtitle>
              <v-card-text>
                <p>{{ dataset.description }}</p>
              </v-card-text>
            </v-card>
          </v-col>
        </v-row>
      </v-card-text>
    </v-card>

    <!-- Manage dataset window-->
    <v-dialog v-model="manageDatasetDialog" max-width="700">
      <v-card>
        <v-card-title class="d-flex justify-center" v-if="lastversion && (isAuthor || isAdmin || isReviewer)">
          <v-icon>mdi-ballot-outline</v-icon>
          Possible actions for this dataset
        </v-card-title>
        <v-divider></v-divider>
        <v-card-text>
          <v-row v-if="lastversion">
            <v-col cols="12">
              <!-- btn reviewer-->
              <div v-if="!DOI.includes('DRAFT') && isReviewer">
                <v-btn 
                    v-if="!dataset.reviewed"
                    color="success"
                    class="mr-2"
                    @click="reviewDialog=true">
                  Accept review
                </v-btn>
                <v-btn 
                    v-if="!dataset.reviewed || (isReviewer && isAdmin)"
                    color="warning"
                    :class="dataset.reviewed? '' : 'ml-5'"
                    @click="unreviewDialog=true">
                  Deny review
                </v-btn>
              </div>
              <div v-else-if="!DOI.includes('DRAFT') && (dataset && dataset.reviewed && (isReviewer && isAdmin))">
                <v-btn 
                    color="error"
                    @click="unreviewDialog=true">
                  Cancel review
                </v-btn>
              </div>
            </v-col>
          </v-row>
          <v-row v-if="lastversion">
            <!-- btn auteur-->
            <v-col cols="12">
              <v-btn v-if="isAuthor || isAdmin"
                variant = "outlined"
                prepend-icon="mdi-pencil"
                color="primary"
                @click="Editdataset">
                Edit Dataset
              </v-btn>
              <v-btn v-if="(isAuthor || isAdmin) && !DOI.includes('DRAFT')"
                variant = "outlined"
                prepend-icon="mdi-lock-open-alert"
                color="primary"
                class="ml-5"
                @click="manageAccess">
                Manage access
              </v-btn>                      
              <!-- btn delete-->
              <v-btn v-if="isAdmin"
                color="error"
                class="ml-5"
                @click="deleteDataset">
                Delete
              </v-btn>
              <v-btn v-else-if="isAuthor && !DOI.includes('DRAFT')"
                color="error"
                class="ml-5"
                @click="askfordelete">
                Ask for delete
              </v-btn>
              <v-btn v-else-if="isAuthor && DOI.includes('DRAFT')"
                color="error"
                class="ml-5"
                @click="deleteDataset">
                Delete draft
              </v-btn>
            </v-col>
          </v-row>
        </v-card-text>
        <v-divider></v-divider>
        <v-card-actions>
          <v-spacer></v-spacer>
          <v-btn variant="text" @click="manageDatasetDialog = false">Close</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- Share Options -->
    <ShareDatasetDialog v-model="shareDialog" :title="metadata?.title || ''" :is-open="metadata['accessType'] === 'Open'" />

    <!-- File Preview window -->
    <v-dialog v-model="previewDialog" max-width="1200">
      <v-card>
        <v-card-title class="d-flex justify-center">
          <v-icon class="mr-2">mdi-eye-outline</v-icon>
          {{ selectedFile ? selectedFile.name : 'File preview' }}
        </v-card-title>
        <v-divider></v-divider>
        <v-card-text>
          <div class="d-flex flex-wrap align-center ga-3 mb-3">
            <v-select
              v-if="sheetNames.length > 1"
              v-model="selectedSheetName"
              :items="sheetNames"
              label="Sheet"
              density="compact"
              hide-details
              style="max-width: 240px;"
            ></v-select>
            <v-select
              v-if="availableNumericColumns.length > 1"
              v-model="selectedYColumn"
              :items="availableNumericColumns"
              label="Numeric column"
              density="compact"
              hide-details
              style="max-width: 280px;"
            ></v-select>
          </div>

          <v-alert v-if="fileError" type="error" variant="tonal" class="mb-3">{{ fileError }}</v-alert>

          <v-card variant="outlined" :loading="fileLoading">
            <v-card-text>
              <div ref="previewRoot" style="width: 100%; min-height: 220px;"></div>
            </v-card-text>
          </v-card>
        </v-card-text>
        <v-divider></v-divider>
        <v-card-actions>
          <v-spacer></v-spacer>
          <v-btn variant="text" @click="previewDialog = false">Close</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- Sampling Point Details window -->
    <v-dialog v-if="metadata['sampling points']" v-model="pointDetailsDialog" max-width="700">
      <v-card v-if="metadata['sampling points']">
        <v-card-title class="d-flex justify-center">
          <v-icon class="mr-2">mdi-map-marker</v-icon>
          {{ selectedPoint?.name }}
        </v-card-title>
        <v-divider></v-divider>
        <v-card-text>
          <div v-if="selectedPoint" class="point-details">
            <v-row class="mb-4">
              <v-col cols="12">
                <p><strong>Description:</strong></p>
                <p>{{ selectedPoint.description }}</p>
              </v-col>
            </v-row>
            <v-row class="mb-4">
              <v-col cols="6">
                <p><strong>Abbreviation:</strong> {{ selectedPoint.abbreviation }}</p>
              </v-col>
              <v-col cols="6">
                <p><strong>Coordinate System:</strong> {{ selectedPoint.coordinateSystem }}</p>
              </v-col>
            </v-row>
            <v-row>
              <v-col cols="4">
                <p><strong>Latitude:</strong></p>
                <p class="font-mono">{{ selectedPoint.latitude }}</p>
              </v-col>
              <v-col cols="4">
                <p><strong>Longitude:</strong></p>
                <p class="font-mono">{{ selectedPoint.longitude }}</p>
              </v-col>
              <v-col cols="4">
                <p><strong>Elevation:</strong></p>
                <p class="font-mono">{{ selectedPoint.elevation }} m</p>
              </v-col>
            </v-row>
          </div>
        </v-card-text>
        <v-divider></v-divider>
        <v-card-actions>
          <v-spacer></v-spacer>
          <v-btn variant="text" @click="pointDetailsDialog = false">Close</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- Metadata Download Dialog -->
    <MetadataDownloadDialog v-model="metadownloadDialog" v-model:format="metadataFormat" @download="downloadMetadata" />

    <!-- Ask for Delete Confirmation Dialog -->
    <v-dialog v-model="deleteDialog" max-width="700">
      <v-card>
        <v-card-title class="d-flex justify-center">
          <v-icon class="mr-2">mdi-delete</v-icon>
          Confirm Deletion Request
        </v-card-title>
        <v-divider></v-divider>
        <v-card-text>
          <div>Are you sure you want to ask an admin to delete this dataset?</div>
          <v-text-field
            v-model="deleteMessage"
            label="Message to admin (required)"
            :rules="[v => !!v || 'Message is required']"
            required
            outlined
            auto-grow
            hide-details="auto"
            type="text"
          ></v-text-field>
        </v-card-text>
        <v-divider></v-divider>
        <v-card-actions>
          <v-spacer></v-spacer>
          <v-btn variant="text" text @click="cancelDelete">Cancel</v-btn>
          <v-btn color="error" :loading="deleteLoading" :disabled="!deleteMessage" @click="confirmDelete">Send Request</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- Version History Dialog -->
    <v-dialog v-model="chooseVersion" max-width="400">
      <v-card>
        <v-card-title class="d-flex justify-center">
          <v-icon class="mr-2">mdi-history</v-icon>
          Version History
        </v-card-title>
        <v-divider></v-divider>
        <v-card-text>
          <div v-if="versionHistory.length === 0">
            <p>No version history available for this dataset.</p>
          </div>
          <div v-else>
            <v-list>
              <v-list-item v-for="(version, index) in versionHistory" :key="index" :prepend-icon="index === 0 ? 'mdi-arrow-right-thin-circle-outline' : 'mdi-history'" class="hover">
                  <v-list-item-title @click="selectVersion(index)" >Version {{ version.version.replace("v", "") }} - {{ formattedDate(version.updatedAt) }} </v-list-item-title>
              </v-list-item>
            </v-list>
          </div>
        </v-card-text>
        <v-divider></v-divider>
        <v-card-actions>
          <v-spacer></v-spacer>
          <v-btn variant="text" text @click="chooseVersion = false">Close</v-btn>
          <v-btn color="primary" text @click="this.$router.go()">Exit version comparison</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

      <!-- fast search Dialog -->
    <ConfirmDialog v-model="fastsearchInfo" icon="mdi-magnify" title="Fast Search" cancel-text="Close">
      Search for datasets quickly by clicking on any item of the list.
    </ConfirmDialog>

      <!-- delete Dialog -->
    <ConfirmDialog v-model="admindeleteDialog" icon="mdi-delete" title="Confirm Deletion" confirm-text="Delete" confirm-color="error" :loading="deleteLoading" @confirm="confirmAdminDelete">
      {{ DOI.includes('DRAFT') ? 'Are you sure you want to delete this draft?' : 'Are you sure you want to delete this dataset?' }}
    </ConfirmDialog>

    <!-- DOI link Dialog-->
    <DoiLinkDialog v-model="openDOILink" :doi="currentDOI || DOI" />

    <!-- Confirm Review Dialog -->
    <ConfirmDialog v-model="reviewDialog" icon="mdi-check" title="Review Dataset" confirm-text="Mark as Reviewed" @confirm="review">
      Are you sure you want to mark this dataset as reviewed?
    </ConfirmDialog>

    <!-- Confirm Unreview Dialog -->
    <v-dialog v-model="unreviewDialog" max-width="700">
      <v-card>
        <v-card-title class="d-flex justify-center">
          <v-icon class="mr-2">mdi-close</v-icon>
          {{dataset.reviewed ? 'Cancel Review' : 'Deny Review'}}
        </v-card-title>
        <v-divider></v-divider>
        <v-card-text>
          <div>Explain briefly to the author(s) why you are {{dataset.reviewed ? 'canceling' : 'denying'}} the review:</div>
          <v-spacer class="my-2"></v-spacer>
          <v-textarea
            label="Reason for denial"
            v-model="reviewMessage"
            rows="4"
            outlined
          ></v-textarea>
          <div>Choose a card to pinpoint what is wrong:</div>
          <v-spacer class="my-2"></v-spacer>
          <div v-for="field in reviewfield" :key="field" class="selected-field">
            <v-row class="align-center" no-gutters>
              <v-col cols="12" md="4" class="d-flex align-center">
                {{ field }} :
              </v-col>
              <v-col cols="12" md="7">
                <v-textarea
                  label="What is wrong with this field?"
                  v-model="messageField[field]"
                  rows="1"
                  outlined
                ></v-textarea>
              </v-col>
              <v-col cols="12" md="1">
                <v-icon color="error" @click="removeFieldFromReview(field)" style="cursor:pointer;" title="Remove this field from the review comment">mdi-delete</v-icon>
              </v-col>
            </v-row>
          </div>

          <div style="display:flex; flex-wrap:wrap; gap:12px; margin-top:12px;">
            <v-card
              v-for="(value, field) in metadata"
              :key="field"
              :class="['review-card', reviewMessage.includes(field) ? 'selected' : '']"
              @click="reviewfield.push(field)"
            >
              <v-card-text v-if="field!='additionalFields'">{{ prettyCard(field) }}</v-card-text>
            </v-card>

            <v-card v-if="metadata['additionalFields'] && metadata['additionalFields'].length > 0"
              v-for="(field, index) in metadata['additionalFields'] || []"
              :class="['review-card', reviewMessage.includes(field) ? 'selected' : '']"
              :key="index"
              @click="reviewfield.push(field.name)"
            >
              <v-card-text>{{ prettyCard(field.name) }}</v-card-text>
            </v-card>

            <v-card 
              v-for="(file, index) in files" 
              :key="index" 
              :class="['review-card', reviewMessage.includes(file.name) ? 'selected' : '']" 
              @click="reviewfield.push(file.name)"
            >
              <v-card-text>{{ prettyCard(file.name) }}</v-card-text>
            </v-card>

          </div>
        </v-card-text>
        <v-divider></v-divider>
        <v-card-actions>
          <v-spacer></v-spacer>
          <v-btn variant="text" text @click="unreviewDialog=false">Cancel</v-btn>
          <v-btn color="error" @click="unreview">{{dataset.reviewed ? 'Cancel review' : 'Deny review'}}</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- Open Access Request Dialog -->
    <v-dialog v-model="openAccessDialog" max-width="700">
      <v-card>
        <v-card-title class="d-flex justify-center">
          <v-icon class="mr-2">mdi-chat-question-outline</v-icon>
          Request Open Access
        </v-card-title>
        <v-divider></v-divider>
        <v-card-text>
          <div>Send a request to the dataset authors to ask for access to the dataset. You can write a message to the authors to explain your request.</div>
          <v-spacer class="my-2"></v-spacer>
          <v-textarea
            label="Your email address"
            v-model="userRequestEmail"
            rows="1"
            :rules="[rules.required(), rules.email()]"
            required
            outlined
          ></v-textarea>
          <v-textarea
            label="Your full name"
            v-model="userFullName"
            rows="1"
            :rules="[rules.required(), rules.safeCharacters()]"
            required
            outlined
          ></v-textarea>
          <v-textarea
            label="Justification for open access request"
            v-model="openAccessMessage"
            rows="4"
            :rules="[rules.safeCharacters()]"
            outlined
            hide-details="auto"
          ></v-textarea>
          <captcha-widget ref="captchaWidget" class="mt-2" v-model="altchaPayload"></captcha-widget>
        </v-card-text>
        <v-divider></v-divider>
        <v-card-actions>
          <v-spacer></v-spacer>
          <v-btn variant="text" text @click="openAccessDialog=false">Cancel</v-btn>
          <v-btn color="primary" @click="requestOpenAccess">Send</v-btn>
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
          <b v-if="accessList.usersWithAccess.length > 0">ORDAR users with access to your dataset:</b>
          <v-list>
            <v-list-item v-for="user in accessList.usersWithAccess" :key="user.id"
              prepend-icon="mdi-circle-small"
            >
              <span style="display:inline-flex; align-items:center; gap:8px;">
                <span>{{user.name}}</span>
                <v-btn size="x-small" v-if="user.id" @click="this.$router.push({ name: 'AuthorPage', params: { id: user.id } })" icon="mdi-account"></v-btn>
                <v-btn size="x-small" icon="mdi-close" color="error" @click="revokeAccess(user.id)" title="Revoke access for this user"></v-btn>
              </span>
              </v-list-item>
          </v-list>
          <b v-if="accessList.emailsWithAccess.length > 0">Others with access to your dataset:</b>
          <v-list>
            <v-list-item v-for="user in accessList.emailsWithAccess" :key="user.id"
              prepend-icon="mdi-circle-small"
            >
              <span style="display:inline-flex; align-items:center; gap:8px;">
                <span>{{user.name}}</span>
                <v-btn size="x-small" icon="mdi-close" color="error" @click="revokeAccess(user.name)" title="Revoke access for this user"></v-btn>
              </span>
              </v-list-item>
          </v-list>
          <b v-if="accessList.tokenLink.length > 0">Link to give access to your dataset:</b>
          <v-list>
            <v-list-item v-for="user in accessList.tokenLink" :key="user.id"
              prepend-icon="mdi-circle-small"
            >
              <span style="display:inline-flex; align-items:center; gap:8px;">
                <span>{{user.name}}</span>
                <v-btn size="x-small" icon="mdi-close" color="error" @click="revokeAccess(user.name)" title="Revoke access for this user"></v-btn>
              </span>
              </v-list-item>
          </v-list>
          <b v-if="accessList.emailsWithAccess.length === 0 && accessList.usersWithAccess.length === 0 && accessList.tokenLink.length === 0">No one has access to your dataset.</b>
        </v-card-text>
        <v-divider></v-divider>
        <v-card-actions>
          <v-spacer></v-spacer>
          <v-btn variant="text" text @click="manageAccessDialog=false">Close</v-btn>
          <v-btn color="primary" text @click="createTokenDialog=true">Create new access link</v-btn>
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
          <v-btn color="primary" text @click="createToken(dataset.id)">Create link</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

  </v-container>
</template>
            
<script>
import api from '@/client/api'
import * as d3 from 'd3'
import * as XLSX from 'xlsx'
import L from 'leaflet'
import { addOpenFreeMapLayer } from '@/utils/baseLayer'
import 'leaflet/dist/leaflet.css'
import proj4 from 'proj4'
import { useAuthStore } from '@/stores/authStore'
import ORCIDlogo from '@/assets/orcid-logo.png'
import DOIlogo from '@/assets/doi-logo.png'
import review from "@/assets/review.png"
import JSZip from 'jszip'
import { useSnackbarStore } from "@/stores/snackbar";
import { rules } from '@/utils/final'
import cc0 from '@/assets/cc0.png'
import ccby from '@/assets/ccby.png'
import ccby_sa from '@/assets/ccby-sa.png'
import ccby_nc from '@/assets/ccby-nc.png'
import ccby_nd from '@/assets/ccby-nd.png'
import ccby_nc_nd from '@/assets/ccby-nc-nd.png'
import ccby_nc_sa from '@/assets/ccby-nc-sa.png'
import { buildCleanExport } from '@/utils/metadataTemplate'
import { processMetadata } from '@/utils/processMetadata'
import CaptchaWidget from '@/components/CaptchaWidget.vue'
import ConfirmDialog from '@/components/dataset/ConfirmDialog.vue'
import ShareDatasetDialog from '@/components/dataset/ShareDatasetDialog.vue'
import DoiLinkDialog from '@/components/dataset/DoiLinkDialog.vue'
import MetadataDownloadDialog from '@/components/dataset/MetadataDownloadDialog.vue'
import ListToggle from '@/components/ListToggle.vue'
import { sha256 } from '@noble/hashes/sha2.js'

const NATIVE_LIMIT = 256 * 1024 * 1024 // 256 MB: below this, use Web Crypto in one shot
const CHUNK = 8 * 1024 * 1024          // 8 MB slices for the incremental path

const toHex = (bytes) => Array.from(bytes, b => b.toString(16).padStart(2, '0')).join('')


export default {
  name: 'DatasetDetails',
  props: { DOI: { type: String, required: true } },
  components: {
    CaptchaWidget,
    ConfirmDialog,
    ShareDatasetDialog,
    DoiLinkDialog,
    ListToggle,
    MetadataDownloadDialog
  },
  data() {
    return {
      leftKeys: ['samples', 'nameSamplingPoints', 'sampleType', 'methodology'],
      rightKeys: ['acronyms', 'identifiers', 'additionalFields'],
      listLimit: 3, // max number of items to show in the list before showing "show more"
      expandedLists: {},   // { [listKey]: true } when expanded
      fileStatus: {},   // { [file.name]: { pct: number | null } }  (absent = idle)
      hashing: {},      // { [file.name]: true } while the hash is being computed
      downloadProgress: {},   // { [file.name]: 0-100 | null }
      zipProgress: 0,
      zipPhase: '',           // '', 'downloading', 'compressing'
      manageDatasetDialog: false,
      shareDialog: false,
      showLink: false,
      latestVDate: null,
      rules: rules,
      openAccessDialog: false,
      openAccessMessage: '',
      userRequestEmail: '',
      userFullName: '',
      manageAccessDialog: false,
      createTokenDialog: false,
      lastversion: true,
      latestVersion: null,
      reviewMessage: '',
      reviewDialog: false,
      reviewfield: [],
      messageField: {},
      unreviewDialog: false,
      Ologo: ORCIDlogo,
      Dlogo: DOIlogo,
      Rlogo: review,
      CC0: cc0,
      CCBY: ccby,
      CCBY_SA: ccby_sa,
      CCBY_NC: ccby_nc,
      CCBY_ND: ccby_nd,
      CCBY_NC_ND: ccby_nc_nd,
      CCBY_NC_SA: ccby_nc_sa,
      tab: null,
      files: [],
      id: null,
      authId:null,
      selectedFile: null,
      fileLoading: false,
      fileError: null,
      fastsearchInfo: false,
      version: null,
      previousData: null,
      parsedData: null,
      renderToken: 0,
      chartType: 'bar',
      lastObjectUrl: null,
      sheetNames: [],
      selectedSheetName: null,
      excelWorkbook: null,
      availableNumericColumns: [],
      selectedYColumn: null,
      dataset: null,
      metadata: ['title', 'subtitle', 'description', 'language', 'category', 'description_keywords', 'auteur', 'measurements', 'institutions', 'fundings', 'publisher', 'methodology', 'acronyms', 'identifiers'],
      loading: true,
      error: null,
      openDOILink: false,
      chooseVersion: false,
      versionHistory: [],
      deleteDialog: false,
      admindeleteDialog: false,
      deleteMessage: '',
      similarDatasets: [],
      deleteLoading: false,
      pointDetailsDialog: false,
      metadownloadDialog: false,
      zipLoading: false,
      downloadingFiles: {},
      metadataFormat: null,
      selectedPoint: null,
      leafletMap: null,
      _markers: [],
      _cityMarkers: [],
      mapResizeHandler: null,
      mapTooltip: null,
      landColor: '#90caf9',
      seaColor: '#e3f2fd',
      countryLabelColor: '#2e3b4e',
      showCountryLabels: true,
      showCities: true,
      cities: [
        { name: 'Paris', latitude: 48.8566, longitude: 2.3522 },
        { name: 'London', latitude: 51.5074, longitude: -0.1278 },
        { name: 'New York', latitude: 40.7128, longitude: -74.006 }
      ],
      cityLabelThreshold: 6,
      currentDOI: null,
      // control expansion panels and close when clicking outside
      leftExpansionPanelsRef: null,
      openPanelLeft: null, // null = all closed; number for single panel index
      previewDialog: false,
      views: 0,
      fileDownloads: [],
      isAuthorized: false,
      accessList: [],
      altchaPayload: null,
      tokenName:'',
    }
  },
  created() {
    this.snackbar = useSnackbarStore(),
    this.authStore = useAuthStore()
  },
  watch: {
    selectedSheetName(newVal, oldVal) {
      if (newVal && newVal !== oldVal) {
        this.onSelectSheet(newVal)
      }
    }
    ,
    DOI(newDOI, oldDOI) {
      if (!newDOI || newDOI === oldDOI) return
      this.loadDataset(newDOI)
    }
    ,
    // Re-render chart when the user picks a different Y column
    selectedYColumn(newVal, oldVal) {
      if (newVal === oldVal) return
      // ensure DOM updates are applied before drawing
      this.$nextTick(() => this.renderChart(this.renderToken))
    },

    // When the preview expansion panel opens, the preview DOM becomes
    // available; re-run the rendering in case a file was visualized while
    // the panel was closed.
    previewPanel(newVal, oldVal) {
      const opened = Array.isArray(newVal) ? newVal.includes(0) : newVal === 0
      if (opened) this.$nextTick(() => this.renderChart(this.renderToken))
    },
    previewDialog(newVal, oldVal) {
      if (!newVal) return
      this.$nextTick(() => this.renderChart(this.renderToken))
    }

  },
  computed: {
    hasLeftContent() { return this.leftKeys.some(this.hasData) },
    hasRightContent() { return this.rightKeys.some(this.hasData) },
    userEmail() {
      return this.authStore.user.email;
    },
    isAuthor() {
      // Check if the current user is one of the authors (by user relationship)
      try {
        if( this.authStore.user?.id && this.dataset?.authors) {
          return this.dataset.authors.some(author => author.id === this.authStore.user.id)
        }
      } catch (e) {
        console.error('Error checking authorship', e)
      }
    },
    isAdmin() {
      // Check if the current user is an admin (by role)
      return this.authStore.user.roles.includes('ROLE_ADMIN') || (this.authStore.user.roles.includes('ROLE_RESTRICTED_ADMIN') && this.authStore.user.research_field.some(userDomain => 
        this.dataset['categories']?.some(datasetDomain => userDomain === datasetDomain)));
    },
    isReviewer() {
      // Check if the current user is a reviewer (by role) 
      // and have at least one research domain that matches a dataset scientific domain
      // and is not an author of the dataset
      
      return ((this.authStore.user.roles.includes('ROLE_REVIEWER') || this.authStore.user.roles.includes('ROLE_RESTRICTED_ADMIN')) 
      && this.authStore.user.research_field.some(userDomain => this.dataset['categories']?.some(datasetDomain => userDomain === datasetDomain))
      && !this.isAuthor)
      || this.authStore.user.roles.includes('ROLE_ADMIN');
      
    },
    currentFile() {
      if (!this.selectedFile) return null
      return this.files.find(file => file.name === this.selectedFile.name && file.url === this.selectedFile.url) || this.selectedFile
    },
    citationDoiList() {
      const rawValue = this.metadata?.citationDoi
        ?? this.metadata?.citationdoi
        ?? this.previousData?.citationDoi
        ?? this.previousData?.citationdoi
      return this.normalizeCitationDoiList(rawValue)
    },
    hasCitationDoi() {
      return this.citationDoiList.length > 0
    },
    displayDoiVersionLabel() {
      const doi = this.currentDOI || this.DOI || ''
      const rawVersion = this.version || this.dataset?.version || ''
      const versionLabel = typeof rawVersion === 'string'
        ? rawVersion.replace('v', 'Version ')
        : ''
      return versionLabel ? `${doi} | ${versionLabel}` : doi
    }
  },
  methods: {
    hasData(key) {
      const value = this.metadata?.[key] ?? this.previousData?.[key]
      return Array.isArray(value) ? value.length > 0 : !!value
    },
    // Raw array for a metadata key (falls back to previous version like the template does)
    listOf(key) {
      const v = this.metadata?.[key] ?? this.previousData?.[key]
      return Array.isArray(v) ? v : []
    },
    visibleItems(key, items) {
      const list = Array.isArray(items) ? items : []
      return this.expandedLists[key] ? list : list.slice(0, this.listLimit)
    },
    toggleList(key) {
      this.expandedLists = { ...this.expandedLists, [key]: !this.expandedLists[key] }
    },
    async createToken(datasetId){
      if (this.tokenName.trim() === '') {
        this.snackbar.trigger({ message: 'Token name cannot be empty.', color: 'error' })
        return
      }
      await api.post(`/api/data/createAccessToken/${datasetId}`,{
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
      this.manageAccessDialog = false
      this.createTokenDialog = false
      this.manageAccess()
    },

    normalizeCitationDoiList(value) {
      const source = Array.isArray(value)
        ? value
        : (value === null || value === undefined ? [] : [value])
      return source
        .map(item => {
          if (item === null || item === undefined) return null
          // Legacy shape: plain string DOI
          if (typeof item === 'string') {
            const trimmed = item.trim()
            return trimmed ? { doi: trimmed, title: '', authors: '' } : null
          }
          // Object shape: { doi, title, author }
          const doi = item.doi ? String(item.doi).trim() : ''
          if (!doi) return null
          return {
            doi,
            title: item.title ? String(item.title).trim() : '',
            authors: item.authors
              ? String(item.authors).trim()
              : (item.author ? String(item.author).trim() : ''),
          }
        })
        .filter(Boolean)
    },

    formattedDate(date) {
      if (!date) return '';
      return new Date(date).toLocaleDateString();
    },

    findLicenseImg(licenseName) {
      if (licenseName === 'Creative Commons zero Universal') {
        return this.CC0}
      if (licenseName === 'Creative Commons Attribution Alone') {
        return this.CCBY}
      if (licenseName === 'Creative Commons Attribution + ShareAlike') {
        return this.CCBY_SA}
      if (licenseName === 'Creative Commons Attribution + NonCommercial') {
        return this.CCBY_NC}
      if (licenseName === 'Creative Commons Attribution + NoDerivatives') {
        return this.CCBY_ND}
      if (licenseName === 'Creative Commons Attribution + NonCommercial + ShareAlike') {
        return this.CCBY_NC_SA}
      if (licenseName === 'Creative Commons Attribution + NonCommercial + NoDerivatives') {
        return this.CCBY_NC_ND}
      
      return null
    },

    findLicenseLink(licenseName) {
      if (licenseName === 'Creative Commons zero Universal') {
        return 'https://creativecommons.org/publicdomain/zero/1.0/'}
      if (licenseName === 'Creative Commons Attribution Alone') {
        return 'https://creativecommons.org/licenses/by/4.0/'}
      if (licenseName === 'Creative Commons Attribution + ShareAlike') {
        return 'https://creativecommons.org/licenses/by-sa/4.0/'}
      if (licenseName === 'Creative Commons Attribution + NonCommercial') {
        return 'https://creativecommons.org/licenses/by-nc/4.0/'}
      if (licenseName === 'Creative Commons Attribution + NoDerivatives') {
        return 'https://creativecommons.org/licenses/by-nd/4.0/'}
      if (licenseName === 'Creative Commons Attribution + NonCommercial + ShareAlike') {
        return 'https://creativecommons.org/licenses/by-nc-sa/4.0/'}
      if (licenseName === 'Creative Commons Attribution + NonCommercial + NoDerivatives') {
        return 'https://creativecommons.org/licenses/by-nc-nd/4.0/'}
      
      return null
    },

    openLicenseLink(licenseName) {
      const link = this.findLicenseLink(licenseName)
      if (link) {
        window.open(link, '_blank')
      } else {
        this.snackbar.trigger({ message: 'License link not found.', color: 'error' })
      }
    },

    visualitionPossible(file){
      const fileName = typeof file === 'string' ? file : file?.name
      if (!fileName || typeof fileName !== 'string') return false
      return ['png', 'jpg', 'jpeg', 'gif', 'bmp', 'webp','xls', 'xlsx', 'xlsm', 'xlsb', 'pdf', 'txt', 'log', 'md'].includes(fileName.split('.').slice(-1)[0].toLowerCase())
    },

    currentFileDownloadCount(file) {
      if (!file) return 0
      const normalize = (value) => {
        if (value === null || value === undefined) return ''
        const raw = String(value)
        const decoded = decodeURIComponent(raw)
        const noQuery = decoded.split('?')[0].split('#')[0]
        return noQuery.trim().toLowerCase()
      }
      const basename = (value) => {
        const normalized = normalize(value)
        if (!normalized) return ''
        const parts = normalized.replace(/\\/g, '/').split('/')
        return parts[parts.length - 1] || normalized
      }
      const withoutExt = (value) => {
        const base = basename(value)
        if (!base) return ''
        const idx = base.lastIndexOf('.')
        return idx > 0 ? base.slice(0, idx) : base
      }
      const variants = (value) => {
        const full = normalize(value)
        const base = basename(value)
        const stem = withoutExt(value)
        return new Set([full, base, stem].filter(Boolean))
      }

      const fileVariants = new Set([
        ...variants(file.saved),
        ...variants(file.name),
        ...variants(file.url),
      ])

      const stat = (this.fileDownloads || []).find(entry => {
        const entryVariants = variants(entry.name)
        for (const fv of fileVariants) {
          for (const ev of entryVariants) {
            if (!fv || !ev) continue
            if (fv === ev || fv.endsWith(ev) || ev.endsWith(fv)) return true
          }
        }
        return false
      })

      if (stat && Number.isFinite(stat.downloads)) return stat.downloads
      const fallback = file.downloads ?? file.download_count ?? file.downloadCount
      return Number.isFinite(Number(fallback)) ? Number(fallback) : 0
    },

    async updateAuthorization() {
      if (this.dataset?.accessList?.includes(this.authStore.user.id) || this.dataset?.userPermitted) {
        this.isAuthorized = true
        return
      }

      const token = this.$route.query.token
      if (!token || !this.dataset?.id) {
        this.isAuthorized = false
        return
      }
      try {
        const response = await api.get('/api/validate-token', { params: { token: token, datasetId: this.dataset.id } })
        this.isAuthorized = response?.status === 200
      } catch (e) {
        this.snackbar.trigger({ message: 'This link is invalid or was revoked.', color: 'error' })
        this.isAuthorized = false
      }
    },

    async manageAccess() {
      const response = await api.get(`/api/data/getUsersWithAccess`, { params: { datasetId: this.dataset.id } })
      .then(response => {
        this.accessList = response.data || []
        this.manageAccessDialog = true
      })
      .catch(response => {
        this.snackbar.trigger({ message: 'Failed to fetch access list: ' + (response?.data?.message || ''), color: 'error' })
      })
    },

    async getStats(){
      if (!this.dataset?.id) {
        this.fileDownloads = []
        return
      }
      api.get(`/api/data/stats/${this.dataset.id}`).then(response => {
        if (response && response.status === 200) {
          const downloads = response.data.downloads || {}
          this.fileDownloads = Object.entries(downloads)
            .filter(([name]) => name !== 'metadata')
            .map(([name, users]) => ({
              name,
              downloads: this.normalizeStatsList(users).length,
            }))
        } else {
          this.snackbar.trigger({ message: 'Failed to fetch dataset statistics: ' + (response?.data?.message || ''), color: 'error' })
        }
      }).catch(e => {
        console.error('Fetch stats failed', e)
        this.snackbar.trigger({ message: 'Failed to fetch dataset statistics', color: 'error' })
      })
    },
    
    normalizeStatsList(entries) {
      if (Array.isArray(entries)) return entries
      if (!entries) return []
      if (typeof entries === 'object') return Object.values(entries)
      return [entries]
    },

    formatStatsEntry(entry) {
      if (entry == null) return ''
      if (typeof entry === 'string' || typeof entry === 'number') return String(entry)
      if (typeof entry === 'object') {
        return entry.email || entry.name || entry.username || entry.user || JSON.stringify(entry)
      }
      return String(entry)
    },

    async review() {
      try{
        const response = await api.post(`/api/data/review/${this.id}`, { status: true, message: '', reviewer: this.userEmail })
        if (response && response.status === 200) {
          if (this.dataset) this.dataset.reviewed = true
          this.reviewDialog = false
          this.snackbar.trigger({ message: 'Dataset marked as reviewed', color: 'success' })
          this.manageDatasetDialog=false
        } 
      } 
      catch (e) {
          const errorText = String(e?.response?.data?.error)
          if (errorText.includes('Failed to send review notification email:')){
            if (this.dataset) this.dataset.reviewed = true
            this.reviewDialog = false
            this.snackbar.trigger({ message: 'Dataset marked as reviewed, but failed to send notification email to the authors. Please contact the authors to inform them about the review.', color: 'warning' })
          }
          else{
            this.snackbar.trigger({ message: 'Failed to mark dataset as reviewed: ' + errorText, color: 'error' })
          }
      }
      
    },

    async unreview() {
      try{
        if (this.reviewfield.length === 0 && !this.reviewMessage) {
          this.snackbar.trigger({ message: 'Please provide a reason for denying/canceling the review, and optionally select fields to specify what is wrong with the dataset.', color: 'warning' })
          return
        }
          let finalMessage = this.reviewMessage
          if (this.reviewfield.length > 0) {
            finalMessage += '\nDetails about the rejection: \n'
          }
          this.reviewfield.forEach(field => {
            const fieldMessage = this.messageField[field] ? `\n- ${field}: ${this.messageField[field]}` : `\n- ${field}`
            finalMessage += fieldMessage
          })
          const response = await api.post(`/api/data/review/${this.id}`, { status: false, message: finalMessage, reviewer: this.userEmail })
          if (response && response.status === 200) {
            if (this.dataset) this.dataset.reviewed = false
            this.unreviewDialog = false
            this.reviewMessage = ''
            this.snackbar.trigger({ message: 'Dataset marked as unreviewed', color: 'warning' })
          }
      }
      catch (e) {
        const errorText = String(e?.response?.data?.error)
        if (errorText.includes('Failed to send review notification email:')){
          if (this.dataset) this.dataset.reviewed = false
          this.unreviewDialog = false
          this.reviewMessage = ''
          this.snackbar.trigger({ message: 'Dataset marked as unreviewed, but failed to send notification email to the authors. Please contact the authors to inform them about the review.', color: 'warning' })
        }
        else{
          this.snackbar.trigger({ message: 'Failed to mark dataset as unreviewed: ' + errorText, color: 'error' })
        }
      }
    },

    removeFieldFromReview(field) {
      this.reviewfield = this.reviewfield.filter(f => f !== field)
    },

    prettyCard(field) {
      if (field === 'citationDOI') return 'Citation DOI'
      if (field === 'accessType') return 'Access Type'
      if (field === 'author') return 'Authors'
      if (field === 'scientificDomain') return 'Scientific Domain'

      return field.charAt(0).toUpperCase() + field.slice(1)
    },

    openPreviewDialog(file) {
      if (!this.visualitionPossible(file)) return
      this.previewDialog = true
      this.visualizeFile(file)
    },

    handleDocumentClick(e) {
      const leftRef = this.$refs && this.$refs.leftExpansionPanelsRef
      const previewRef = this.$refs && this.$refs.previewExpansionPanelsRef
      const leftNode = leftRef && (leftRef.$el || leftRef)
      const previewNode = previewRef && (previewRef.$el || previewRef)

      // If click is inside either expansion panels, do nothing
      if ((leftNode && leftNode.contains(e.target)) || (previewNode && previewNode.contains(e.target))) return

      // Ignore clicks on common interactive overlays so choosing a value in a menu
      // or datepicker won't close the panels. Add selectors as needed for custom components.
      const ignoreSelector = [
        'input', 'textarea', 'select',
        '.v-menu__content', '.v-select__content', '.v-list-item', '.v-dialog', '.v-overlay', '.v-menu', '.v-date-picker', '[role="listbox"]',
        'a[download]'
      ].join(', ')
      if (e.target.closest && e.target.closest(ignoreSelector)) return

      // Leaflet can render interactive layers/popups with their own internal DOM;
      // treat any click in/around the map as internal so panels stay open.
      const mapSelector = [
        '#map-container',
        '.leaflet-container',
        '.leaflet-pane',
        '.leaflet-marker-pane',
        '.leaflet-overlay-pane',
        '.leaflet-popup',
        '.leaflet-tooltip',
        '.leaflet-control',
      ].join(', ')
      if (e.target.closest && e.target.closest(mapSelector)) return

      // Otherwise close both panels
      this.openPanelLeft = null
    },

    searchByKeyword(keyword) { this.$router.push({ name: 'SearchResults', query: { q: keyword } }) },

    searchByCategory(category) { this.$router.push(
        { name: "CategoryResults", params: { category } },
        { query: { q: "" } },
    )},

    openCitationDoi(doi) {
      if (!doi) return
      const encodedDoi = encodeURIComponent(doi)
      window.open(`https://doi.org/${encodedDoi}`, '_blank')
    },

    async loadDataset(doi) {
      this.loading = true
      this.error = null
      this.similarDatasets = []
      // ensure resize handler is set
      this.mapResizeHandler = () => this.handleMapResize()
      window.addEventListener('resize', this.mapResizeHandler)
      try {
        let response = null;
        if (doi.includes("DRAFT")) {
            const encodedDoi = encodeURIComponent(doi.split('/'))
            response = await api.get(`/api/data/show/${encodedDoi}`, { params: { "draft": true, "user": this.getEffectiveUserId(), "role": this.authStore.user.role } })
        } else {
          const encodedDoi = encodeURIComponent(doi.split('/'))
          response = await api.get(`/api/data/show/${encodedDoi}`, { params: { "draft": false, "user": this.getEffectiveUserId(), "role": this.authStore.user.role, "token": this.$route.query.token } })
        }

        if (response.data.message){
          doi = response.data.message.split(":")[1].trim()
          this.$router.push({path: "/data/show/" + doi})
        }
        this.dataset = response.data.dataset
        this.metadata = await processMetadata(response.data.metadata || {}, this.dataset.categories)
        this.version = this.dataset.version
        this.latestVDate = this.dataset.updatedAt
        this.fetchFilesFromDataset(response.data.doc)
        this.id = response.data.dataset.id
        await this.updateAuthorization()
        this.loading = false
        api.post('/api/stats/views', { datasetId: this.dataset.id, user: this.getEffectiveUserId() })
        this.views = response.data.views || 0
        await this.getStats()
        await this.$nextTick()
        if (this.metadata && this.metadata['sampling points'] && this.metadata['sampling points'].length > 0) this.renderMap()

        // fetch similar datasets after we have the numeric id
        try {
          const sim = await api.get('/api/data/searchSimilarDocuments', { params: { datasetId: this.id } })
          this.similarDatasets = sim.data
        } catch (err) {
          console.error('Failed to load similar datasets', err)
        }
      } catch (err) {
        if (err?.response?.status === 410) {
          this.error = 'Dataset deleted'
          this.loading = false
          this.isAuthorized = false
          return
        }
        this.error = 'Failed to load dataset'
        this.loading = false
        this.isAuthorized = false
      }
    },

    refresh() {
      location.reload()
    },

    isChanged(key) {
      if (!this.previousData) return false
      if (key === 'citationDoi') {
        const previousCitationDoi = this.normalizeCitationDoiList(this.previousData.citationDoi ?? this.previousData.citationdoi)
        const currentCitationDoi = this.normalizeCitationDoiList(this.metadata?.citationDoi ?? this.metadata?.citationdoi)
        return JSON.stringify(previousCitationDoi) !== JSON.stringify(currentCitationDoi)
      }
      if (key === 'DOI') {
        return this.DOI !== this.currentDOI
      }
      if (key === 'files') {
        const prevFiles = this.previousData.files || []
        const currentFiles = this.files || []
        if (prevFiles.length !== currentFiles.length) return true
        // compare file lists by name and hash (if available)
        for (let i = 0; i < prevFiles.length; i++) {
          const a = prevFiles[i]
          const b = currentFiles.find(f => f.name === a.name)
          if (!b) return true
          if (a.hash && b.hash && a.hash !== b.hash) return true
        }
        return false
      }
      if (key === 'version'){
        return this.version !== this.latestVersion
      }
      const a = this.previousData[key] === undefined ? null : this.previousData[key]
      const b = this.metadata ? (this.metadata[key] === undefined ? null : this.metadata[key]) : null
      try {
        return JSON.stringify(a) !== JSON.stringify(b)
      } catch (e) {
        return a !== b
      }
    },

    askVersionNumber(){
      this.chooseVersion = true
       try {
        api.get(`/api/data/searchVersioning`, { params :{ datasetId: this.id } })
        .then(response => {
          this.versionHistory = response.data.versions;
        })
      } catch (err) {
        this.snackbar.trigger({ message: 'Failed to load version history', color: 'error' })
        console.error(err)
      }
    },

    async selectVersion(index){
      if (this.version === this.versionHistory[index].version){
        this.chooseVersion = false
        return
      }
      this.lastversion = false
      this.latestVersion = this.version
      this.chooseVersion = false
      this.previousData = this.metadata
      this.previousData.files = this.files
      this.dataset = this.versionHistory[index]
      this.metadata = await processMetadata(JSON.parse(JSON.stringify(this.dataset.metadata)) || {}, this.dataset.categories)
      this.fetchFilesFromDataset(this.dataset.doc)
      this.version = this.dataset.version
      this.currentDOI = this.dataset.DOI
      this.dataset.id = this.dataset.originalId // to find the versioned dataset by numeric id for stats and similar datasets
      this.views = this.dataset.views
      api.post('/api/stats/views', { datasetId: this.dataset.id, user: this.getEffectiveUserId() })
      this.getStats()
    },

    askfordelete() {
      this.deleteDialog = true
    },

    deleteDataset() {
      this.admindeleteDialog = true
    },

    async confirmDelete() {
      this.deleteLoading = true
      try {
        await api.post(`/api/data/delete-request/${this.id}`, { email: this.userEmail, message: this.deleteMessage })
        this.deleteDialog = false
        this.deleteMessage = ''
        this.snackbar.trigger({ message: 'Dataset deletion requested successfully.', color: 'success' })
      } catch (err) {
        this.snackbar.trigger({ message: 'Failed to request dataset deletion.', color: 'error' })
        console.error(err)
      } finally {
        this.deleteLoading = false
      }
    },

    async confirmAdminDelete() {
      this.deleteLoading = true
      try {
        if (!this.DOI.includes("DRAFT")){
          await api.post(`/api/data/delete/${this.id}`, { email: this.userEmail})
        }
        else {
          await api.post(`/api/data/delete-draft/${this.id}`, { email: this.userEmail})
        }
        this.admindeleteDialog = false
        this.deleteMessage = ''
        this.snackbar.trigger({ message: 'Dataset deleted successfully.', color: 'success' })
        this.$router.push('/')
      } catch (err) {
        this.snackbar.trigger({ message: 'Failed to delete dataset.', color: 'error' })
        console.error(err)
      } finally {
        this.deleteLoading = false
      }
    },

    async fetchFilesFromDataset(docs) {
      this.files = []
      if (Array.isArray(docs)) {
        docs.forEach(doc => {
          const url = doc.download_url || doc.url || doc.path || ''
          // accept checksum if provided by backend (common keys: checksum, hash, sha256)
          const providedHash = doc.checksum || doc.hash || doc.sha256 || null
          this.files.push({ name: doc.original || doc.name || doc.saved || 'file', url, saved: doc.saved || null, missing: !!doc.missing_file, hash: providedHash })
        })
      }
      this.tab = this.files.length > 0 ? this.files[0].name : null
      this.selectedFile = this.currentFile
    },

    setFileStatus(key, status) {
      this.fileStatus = { ...this.fileStatus, [key]: status }
    },
    clearFileStatus(key) {
      const { [key]: _removed, ...rest } = this.fileStatus
      this.fileStatus = rest
    },

    async downloadFile(file) {
      const key = file.name
      if (this.fileStatus[key]) return
      this.setFileStatus(key, { pct: 0 })
      try {
        const response = await api.get('/api/data/download/', {
          params: { url: file.url, user: this.getEffectiveUserId(), dataset: this.dataset.id, download: true, token: this.$route.query.token },
          responseType: 'blob',
          onDownloadProgress: (e) => {
            this.setFileStatus(key, { pct: e.total ? Math.round((e.loaded / e.total) * 100) : null })
          }
        })
        const blob = response.data

        // 1. Give the file to the browser right away
        const blobUrl = URL.createObjectURL(blob)
        const link = document.createElement('a')
        link.href = blobUrl
        link.download = file.name || 'download'
        document.body.appendChild(link)
        link.click()
        document.body.removeChild(link)
        // don't revoke immediately: Firefox/Safari can cancel the save
        setTimeout(() => URL.revokeObjectURL(blobUrl), 10000)

        // 2. Stop the spinner now
        this.clearFileStatus(key)

        // 3. Hash in the background (not awaited)
        this.hashing = { ...this.hashing, [key]: 0 }
        this.computeSHA256(blob, (p) => { this.hashing = { ...this.hashing, [key]: p } })
          .then((sha) => {
            const idx = this.files.findIndex(f => f.name === file.name && f.url === file.url)
            if (idx !== -1) this.files[idx].hash = sha
            else file.hash = sha
            this.selectedFile = this.currentFile
          })
          .catch((e) => console.warn('Hash computation failed', e))
          .finally(() => {
            const { [key]: _h, ...rest } = this.hashing
            this.hashing = rest
          })
      } catch (e) {
        // Handle HTTP errors (like 404) and show snackbar
        let errorMsg = 'Failed to download file.';
        if (e.response && e.response.data) {
          try {
            const errorBlob = e.response.data;
            if (errorBlob instanceof Blob) {
              const errorText = await errorBlob.text();
              const errorObj = JSON.parse(errorText);
              if (errorObj.error) errorMsg = 'Failed to download file: ' + errorObj.error;
            } else if (typeof errorBlob === 'string') {
              errorMsg = 'Failed to download file: ' + errorBlob;
            }
          } catch {}
        }
        this.snackbar.trigger({ message: errorMsg, color: 'error' });
        console.error('Download failed', e);
        this.fileError = errorMsg;
      } finally {
        this.clearFileStatus(key) // safety net, harmless if already cleared
      }
    },

    /*
      visualizeFile(file) - overall workflow:
      1. Increase a render token to cancel stale renders if user switches files quickly.
      2. Mark loading state and reset previous parsing/chart state.
      3. Download the file blob from the backend (`/api/data/download/`).
      4. Optionally compute and store a SHA-256 hash for user verification.
      5. Detect file extension and branch parsing logic by type:
         - images: create object URL and show image preview
         - pdf: create object URL and embed PDF
         - plain text: read as text and show in a `<pre>` block
         - spreadsheets (xls/xlsx): parse with `xlsx`, extract sheet names
           and call `parseExcelSheetAndRender` for the selected sheet
         - json/csv: parse with `JSON.parse` or `d3.csvParse`
      6. After parsing, compute available numeric columns and select a default
         numeric column for charting (`availableNumericColumns`, `selectedYColumn`).
      7. Store `parsedData` and call `renderChart()` to draw the preview/chart.
    */
    async visualizeFile(file) {
      this.renderToken += 1
      const myToken = this.renderToken
      this.fileLoading = true
      this.fileError = null
      this.parsedData = null
      this.availableNumericColumns = []
      this.selectedYColumn = null
      // clear any previous Excel-specific state so sheet selector disappears
      this.sheetNames = []
      this.selectedSheetName = null
      this.excelWorkbook = null
      try {
        const response = await api.get('/api/data/download/', { params:  { url: file.url, user: this.getEffectiveUserId(), dataset: this.dataset.id, download: false, token: this.$route.query.token }, responseType: 'blob' })
        const blob = response.data
        // compute sha-256 so the user can compare it before/after download
        try {
          const sha = await this.computeSHA256(blob)
          const idx = this.files.findIndex(f => f.name === file.name && f.url === file.url)
          if (idx !== -1) {
            this.files[idx].hash = sha
          } else {
            file.hash = sha
          }
          this.selectedFile = this.currentFile
        } catch (e) {
          console.warn('Hash computation failed', e)
        }
        const ext = (file.name || '').split('.').pop().toLowerCase()
        if (['png', 'jpg', 'jpeg', 'gif', 'bmp', 'webp'].includes(ext)) {
          const url = URL.createObjectURL(blob)
          if (this.lastObjectUrl) URL.revokeObjectURL(this.lastObjectUrl)
          this.lastObjectUrl = url
          this.selectedFile = file
          this.parsedData = { type: 'image', url }
          this.fileLoading = false
          this.$nextTick(() => this.renderChart(myToken))
          return
        }
        else if (ext === 'pdf') {
          const url = URL.createObjectURL(blob)
          if (this.lastObjectUrl) URL.revokeObjectURL(this.lastObjectUrl)
          this.lastObjectUrl = url
          this.selectedFile = file
          this.parsedData = { type: 'pdf', url }
          this.fileLoading = false
          this.$nextTick(() => this.renderChart(myToken))
          return
        }
        else if (ext === 'txt' || ext === 'log' || ext === 'md') {
          const text = await blob.text()
          this.selectedFile = file
          this.parsedData = { type: 'text', text }
          this.fileLoading = false
          this.$nextTick(() => this.renderChart(myToken))
          return
        }
        else if (['xls', 'xlsx', 'xlsm', 'xlsb'].includes(ext)) {
          try {
            const arrayBuffer = await blob.arrayBuffer()
            const workbook = XLSX.read(arrayBuffer, { type: 'array' })
            // save workbook and sheet names so user can switch sheets
            this.excelWorkbook = workbook
            this.sheetNames = Array.isArray(workbook.SheetNames) ? workbook.SheetNames.slice() : []
            this.selectedSheetName = this.sheetNames[0] || null
            // parse the initially selected sheet and render
            this.selectedFile = file
            await this.parseExcelSheetAndRender(this.selectedSheetName, workbook, myToken)
            return
          } catch (e) {
            console.error('Excel parse failed', e)
            this.fileError = 'Failed to parse Excel file'
            return
          }
        }
        else if (ext !== 'json' && ext !== 'csv') {
          this.fileError = 'Unsupported file type for visualization'
          return
        }
        const text = await blob.text();
        let data = null;

        if (ext === 'json') {
          try { data = JSON.parse(text) } catch (e) { data = null; this.fileError = 'Failed to parse JSON file' }
        } else {
          data = d3.csvParse(text)
        }

        this.parsedData = data
        // determine numeric columns for column selector
        if (Array.isArray(data) && data.length > 0) {
          const columns = Object.keys(data[0] || {})
          const isNumeric = v => {
            if (v === null || v === undefined) return false
            const s = String(v).trim()
            if (s === '') return false
            const normalized = s.replace(/\s+/g, '').replace(',', '.')
            return !isNaN(parseFloat(normalized))
          }
          const numericCols = columns.filter(col => data.some(r => isNumeric(r[col])))
          this.availableNumericColumns = numericCols
          this.selectedYColumn = this.selectedYColumn && numericCols.includes(this.selectedYColumn) ? this.selectedYColumn : (numericCols[0] || null)
        } else {
          this.availableNumericColumns = []
          this.selectedYColumn = null
        }
        this.selectedFile = file
        this.fileLoading = false
        this.$nextTick(() => this.renderChart(myToken))
      } catch (e) {
        console.error('Visualize failed', e)
        this.fileError = 'Failed to load/parse file for visualization'
      } finally {
        this.fileLoading = false
      }
    },

    async computeSHA256(blob, onProgress) {
      if (blob.size <= NATIVE_LIMIT && crypto?.subtle) {
        try {
          const buffer = await blob.arrayBuffer()
          const digest = await crypto.subtle.digest('SHA-256', buffer)
          return toHex(new Uint8Array(digest))
        } catch (e) {
          console.warn('Native SHA-256 failed, falling back to chunked hashing', e)
        }
      }

      const hasher = sha256.create()
      for (let offset = 0; offset < blob.size; offset += CHUNK) {
        const buf = await blob.slice(offset, offset + CHUNK).arrayBuffer()
        hasher.update(new Uint8Array(buf))
        if (onProgress) onProgress(Math.min(100, Math.round(((offset + CHUNK) / blob.size) * 100)))
        await new Promise(r => setTimeout(r, 0)) // let the UI breathe between chunks
      }
      return toHex(hasher.digest())
    },

    Editdataset() {
      this.$router.push({ name: 'ModifyDataset', params: { id: this.id } });
    },

    /*
      renderChart(token):
      - Guard using `token` vs `this.renderToken` to avoid rendering stale data
        after the user switched files.
      - Supports multiple preview types via `this.parsedData.type`:
        - `image`: append an `<img>` using object URL
        - `pdf`: append an `<object>` to embed PDF
        - `text`: show a `<pre>` block
        - array-of-objects (table-like data): build a numeric chart
      - For tabular data:
        1. Detect numeric columns (and keep `availableNumericColumns` in sync).
        2. Use `selectedYColumn` (from the user's selector) if valid, otherwise
           pick the first numeric column.
        3. Clean and change values, filter invalid rows, then draw a simple
           bar chart with D3 and render a small HTML preview table of rows.
      - The function is defensive and aborts if DOM is gone or token mismatches.
    */
    renderChart(token) {
      // Ignore render if token is stale (user switched files)
      if (typeof token !== 'undefined' && token !== this.renderToken) return

      // Get the preview container element (created by template ref)
      const container = this.$refs && this.$refs.previewRoot ? this.$refs.previewRoot : null
      if (!container || (typeof container.isConnected !== 'undefined' && !container.isConnected)) return

      try {
        // Clear previous preview content
        container.innerHTML = ''

        // No parsed data -> show helper message
        if (!this.parsedData) { container.innerHTML = '<p class="text-muted">No data to display.</p>'; return }

        // IMAGE preview: append img element
        if (this.parsedData.type === 'image') {
          const img = document.createElement('img')
          img.src = this.parsedData.url
          img.style.maxWidth = '100%'
          img.style.height = 'auto'
          container.appendChild(img)
          return
        }

        // PDF preview: embed object
        if (this.parsedData.type === 'pdf') {
          const obj = document.createElement('object')
          obj.data = this.parsedData.url
          obj.type = 'application/pdf'
          obj.width = '100%'
          obj.height = '600'
          container.appendChild(obj)
          return
        }

        // TEXT preview: show a preformatted block
        if (this.parsedData.type === 'text') {
          const pre = document.createElement('pre')
          pre.style.whiteSpace = 'pre-wrap'
          pre.textContent = this.parsedData.text
          container.appendChild(pre)
          return
        }

        // TABULAR data (array-of-objects)
        if (Array.isArray(this.parsedData) && this.parsedData.length > 0) {
          // derive column headers from first row
          const columns = Object.keys(this.parsedData[0] || {})

          // helper to detect numeric-like values for charting
          const isNumeric = v => {
            if (v === null || v === undefined) return false
            const s = String(v).trim()
            if (s === '') return false
            const normalized = s.replace(/\s+/g, '').replace(',', '.')
            return !isNaN(parseFloat(normalized))
          }

          // list numeric-capable columns
          const numericCols = columns.filter(col => this.parsedData.some(r => isNumeric(r[col])))

          // if availableNumericColumns wasn't set earlier, populate it
          if (!this.availableNumericColumns || this.availableNumericColumns.length === 0) this.availableNumericColumns = numericCols
          if (numericCols.length === 0) {
            container.innerHTML = '<p class="text-muted">No numeric columns found for charting.</p>'; 
            // still change window title to reflect the file name, even if no chart is drawn
            document.title = `${this.selectedFile?.name || 'Unnamed File'}`
            return 
          }

          // choose Y column: user-selected or first numeric column
          const yCol = this.selectedYColumn && numericCols.includes(this.selectedYColumn) ? this.selectedYColumn : numericCols[0]

          // change rows into numeric pairs for d3 chart
          const data = this.parsedData.map((d, i) => {
            const raw = d[yCol]
            if (!isNumeric(raw)) return { x: i, y: NaN }
            const cleaned = String(raw).replace(/\s+/g, '').replace(',', '.')
            // strip non-numeric characters except 0-9, dot, minus, exponent
            const cleaned2 = cleaned.replace(/[^0-9eE.\-+]/g, '')
            const val = parseFloat(cleaned2)
            return { x: i, y: isFinite(val) ? val : NaN }
          }).filter(d => isFinite(d.y))

          if (data.length === 0) { container.innerHTML = '<p class="text-muted">No valid numeric rows for charting.</p>'; return }

          // create a simple responsive SVG bar chart with margins
          const width = Math.max(400, container.clientWidth - 40)
          const height = 300
          const margin = { top: 20, right: 20, bottom: 30, left: 40 }
          try {
            if (token !== undefined && token !== this.renderToken) return
            const svg = d3.select(container).append('svg').attr('width', width).attr('height', height)
            const x = d3.scaleBand().domain(data.map(d => d.x)).range([margin.left, width - margin.right]).padding(0.1)
            const y = d3.scaleLinear().domain([0, d3.max(data, d => d.y) || 0]).nice().range([height - margin.bottom, margin.top])
            const xAxis = g => g.attr('transform', `translate(0,${height - margin.bottom})`).call(d3.axisBottom(x).tickValues(x.domain().filter((d, i) => !(i % Math.ceil(data.length / 10)))).tickFormat(d => d))
            const yAxis = g => g.attr('transform', `translate(${margin.left},0)`).call(d3.axisLeft(y))
            svg.append('g').call(xAxis)
            svg.append('g').call(yAxis)
            svg.append('g').selectAll('rect').data(data).join('rect')
              .attr('x', d => x(d.x))
              .attr('y', d => y(d.y))
              .attr('height', d => {
                const h = y(0) - y(d.y)
                return isFinite(h) ? h : 0
              })
              .attr('width', x.bandwidth())
              .attr('fill', '#3f51b5')
            svg.append('text').attr('x', width / 2).attr('y', margin.top).attr('text-anchor', 'middle').attr('font-size', '12px').text(`${this.selectedFile?.name || ''} — ${yCol}`)
          } catch (e) { console.warn('Aborted drawing chart', e); return }

          // Build a lightweight HTML preview table and wrap it so it's
          // horizontally and vertically scrollable. Render ALL rows so the
          // user can scroll through the full dataset preview.
          const rowHeight = 28 // px, approximate per-row height
          const headerHeight = 36
          const table = document.createElement('table')
          table.style.width = '100%'
          table.style.marginTop = '8px'
          table.style.borderCollapse = 'collapse'
          // ensure wide tables are scrollable: min-width based on column count
          const estimatedColumnWidth = 140
          const minTableWidth = Math.max(600, columns.length * estimatedColumnWidth)
          table.style.minWidth = `${minTableWidth}px`

          const thead = document.createElement('thead')
          const tr = document.createElement('tr')
          columns.forEach(col => {
            const th = document.createElement('th')
            th.textContent = col
            th.style.border = '1px solid #ddd'
            th.style.padding = '4px'
            th.style.background = '#fafafa'
            tr.appendChild(th)
          })
          thead.appendChild(tr)
          table.appendChild(thead)

          const tbody = document.createElement('tbody')
          // render every row in the parsed data so vertical scrolling reveals all lines
          this.parsedData.forEach(row => {
            const tr = document.createElement('tr')
            columns.forEach(col => {
              const td = document.createElement('td')
              // show '-' for empty/blank values to make missing data obvious
              const raw = row[col]
              td.textContent = (raw === null || raw === undefined || String(raw).trim() === '') ? '' : raw
              td.style.border = '1px solid #eee'
              td.style.padding = '4px'
              tr.appendChild(td)
            })
            tbody.appendChild(tr)
          })
          table.appendChild(tbody)
          // wrapper providing both horizontal and vertical scrolling
          const tableWrapper = document.createElement('div')
          tableWrapper.style.overflowX = 'auto'
          // always allow vertical scrolling so all rows can be reached
          tableWrapper.style.overflowY = 'auto'
          // limit the preview height to a sensible viewport fraction so the
          // table gets its own vertical scrollbar while still allowing the user
          // to scroll through all rows. 60vh gives a good balance on most screens.
          tableWrapper.style.maxHeight = '60vh'
          tableWrapper.style.width = '100%'
          tableWrapper.appendChild(table)

          try { if (token !== undefined && token !== this.renderToken) return; container.appendChild(tableWrapper) } catch (e) { console.warn('Aborted appending table', e) }
          return
        }

        // fallback: unsupported file preview
        container.innerHTML = '<p class="text-muted">Unsupported file type for preview.</p>'
      } catch (e) { console.warn('renderChart aborted', e) }
    },

    /*
      parseExcelSheetAndRender(sheetName, workbook, token):
      - Centralizes Excel sheet parsing so switching sheets does not re-download.
      - Uses `XLSX.utils.sheet_to_json` to get an array-of-objects representation
        where each object is a row keyed by column header.
      - Performs light sanitization on cell values to remove common placeholder
        markers and to convert cell objects (with `.w`, `.v`, `.f`) into strings.
      - After sanitization, sets `parsedData` and computes numeric columns
        (populates `availableNumericColumns` and `selectedYColumn`) so the
        UI selector and `renderChart` know which columns are chartable.
      - Calls `renderChart(token)` so the preview updates after parsing.
    */
    async parseExcelSheetAndRender(sheetName, workbook, token) {
      if (!workbook || !sheetName) {
        this.parsedData = []
        this.selectedFile = this.selectedFile || null
        this.fileLoading = false
        this.$nextTick(() => this.renderChart(token))
        return
      }
      try {
        const sheet = workbook.Sheets[sheetName]
        let json = XLSX.utils.sheet_to_json(sheet, { defval: '' })
        // Basic sanitization: replace common placeholder markers with empty strings
        const emptyExact = /^(?:__EMPTY(?:_\d+)?|_?empty(?:_[a-z0-9]+)?)$/i
        const emptyContains = /\bempty\b/i
        json = json.map(row => {
          Object.keys(row).forEach(k => {
            let v = row[k]
            if (v === null || v === undefined) { row[k] = ''; return }
            if (typeof v === 'object') {
              if (v.w) v = v.w
              else if (v.v) v = v.v
              else if (v.f) v = v.f
              else v = JSON.stringify(v)
            }
            const s = String(v).trim()
            if (s === '' || emptyExact.test(s) || (emptyContains.test(s) && s.length < 40)) row[k] = ''
            else row[k] = v
          })
          return row
        })
        // Normalize headers such as '__EMPTY_1' -> 'column 1' for clarity
        json = this.normalizeParsedHeaders(json)
        this.parsedData = json
        // determine numeric columns for column selector
        if (Array.isArray(json) && json.length > 0) {
          const columns = Object.keys(json[0] || {})
          const isNumeric = v => {
            if (v === null || v === undefined) return false
            const s = String(v).trim()
            if (s === '') return false
            const normalized = s.replace(/\s+/g, '').replace(',', '.')
            return !isNaN(parseFloat(normalized))
          }
          const numericCols = columns.filter(col => json.some(r => isNumeric(r[col])))
          this.availableNumericColumns = numericCols
          this.selectedYColumn = this.selectedYColumn && numericCols.includes(this.selectedYColumn) ? this.selectedYColumn : (numericCols[0] || null)
        } else {
          this.availableNumericColumns = []
          this.selectedYColumn = null
        }
        this.selectedFile = this.selectedFile || null
        this.fileLoading = false
        this.$nextTick(() => this.renderChart(token))
      } catch (e) {
        console.error('Failed to parse sheet', e)
        this.fileError = 'Failed to parse Excel sheet'
        this.fileLoading = false
      }
    },

    // Normalize parsed headers generated by CSV/Excel parsers.
    // Maps header names containing placeholders like '__EMPTY_3' or
    // '_empty_3' to 'column 3'. If a placeholder has no number (e.g. '__EMPTY')
    // it is mapped to 'column 0'. Ensures all headers are unique.
    normalizeParsedHeaders(data) {
      if (!Array.isArray(data) || data.length === 0) return data
      const first = data[0]
      const origCols = Object.keys(first)
      const mapping = {}
      const used = new Map()
      origCols.forEach((col, idx) => {
        const cs = String(col || '')
        const hasEmptyToken = /__?EMPTY|_?empty/i.test(cs)
        let target = null
        if (hasEmptyToken) {
          // If the header contains a number, use it (e.g. __EMPTY_3 -> column 3)
          const numMatch = cs.match(/(\d+)/)
          if (numMatch && numMatch[1]) target = `column ${numMatch[1]}`
          else target = `column 0`
        } else {
          // fallback: if header is blank-like or generic 'column...' assign index-based name
          if (!cs || cs.trim() === '' || /^column\s*\d*$/i.test(cs)) target = `column ${idx + 1}`
          else target = cs
        }
        // ensure uniqueness
        if (used.has(target)) {
          const count = used.get(target) + 1
          used.set(target, count)
          target = `${target}_${count}`
        } else {
          used.set(target, 1)
        }
        mapping[col] = target
      })
      // rebuild rows with renamed keys
      const out = data.map(row => {
        const nr = {}
        Object.keys(row).forEach(k => {
          const nk = mapping[k] || k
          nr[nk] = row[k]
        })
        return nr
      })
      return out
    },

    // Called by the sheet selection UI when the user picks another sheet.
    onSelectSheet(name) {
      if (!name || !this.excelWorkbook) return
      // re-parse the selected sheet and re-render
      this.fileLoading = true
      this.parseExcelSheetAndRender(name, this.excelWorkbook, this.renderToken)
    },

    handleMapResize() {
      if (this.metadata && this.metadata['sampling points'] && this.metadata['sampling points'].length > 0) this.renderMap()
    },

    getWGS84Proj4Def(coordinateSystem) {
      if (!coordinateSystem) return null

      const normalized = coordinateSystem
        .trim()
        .toUpperCase()
        .replace(/[()/_-]+/g, ' ')
        .replace(/\s+/g, ' ')

      const coordinateSystemAliases = {
        'WGS84': 'WGS84 GREENWICH',
        'WGS 84': 'WGS84 GREENWICH',
        'WGS 1984': 'WGS84 GREENWICH',
        'WGS84 GREENWICH': 'WGS84 GREENWICH',
        'EPSG:4326': 'WGS84 GREENWICH',
        'WGS84 UTM 32': 'WGS84 UTM 32',
        'WGS84 UTM32': 'WGS84 UTM 32',
        'ED50 GREENWICH': 'ED50 GREENWICH',
        'ED50 UTM 32': 'ED50 UTM 32',
        'ED50 UTM32': 'ED50 UTM 32',
        'NTF MERIDIAN OF PARIS': 'NTF MERIDIAN OF PARIS',
        'NTF LAMBERT 1': 'NTF LAMBERT 1',
        'NTF LAMBERT I': 'NTF LAMBERT 1',
        'NTF LAMBERT 2 EXTEND': 'NTF LAMBERT 2 EXTEND',
        'NTF LAMBERT II EXTEND': 'NTF LAMBERT 2 EXTEND',
        'NTF LAMBERT 2 ETENDU': 'NTF LAMBERT 2 EXTEND',
        'RGF93 PROJECTION LAMBERT93': 'RGF93 PROJECTION LAMBERT93',
        'RGF93 PROJECTION LAMBERT 93': 'RGF93 PROJECTION LAMBERT93',
        'RGF93 LAMBERT 93': 'RGF93 PROJECTION LAMBERT93',
      }

      const canonical = coordinateSystemAliases[normalized]
      if (!canonical || canonical === 'WGS84 GREENWICH') return null

      const defs = {
        'NTF MERIDIAN OF PARIS': '+proj=longlat +ellps=clrk80ign +pm=paris +towgs84=-168,-60,320,0,0,0,0 +no_defs',
        'ED50 GREENWICH': '+proj=longlat +ellps=intl +towgs84=-87,-98,-121,0,0,0,0 +no_defs',
        'NTF LAMBERT 1': '+proj=lcc +lat_1=49.5 +lat_0=49.5 +lon_0=0 +k_0=0.99987742 +x_0=600000 +y_0=200000 +ellps=clrk80ign +pm=paris +towgs84=-168,-60,320,0,0,0,0 +units=m +no_defs',
        'NTF LAMBERT 2 EXTEND': '+proj=lcc +lat_1=45.8989188892 +lat_2=47.6960144189 +lat_0=46.8 +lon_0=0 +x_0=600000 +y_0=2200000 +ellps=clrk80ign +pm=paris +towgs84=-168,-60,320,0,0,0,0 +units=m +no_defs',
        'ED50 UTM 32': '+proj=utm +zone=32 +ellps=intl +towgs84=-87,-98,-121,0,0,0,0 +units=m +no_defs',
        'WGS84 UTM 32': '+proj=utm +zone=32 +datum=WGS84 +units=m +no_defs',
        'RGF93 PROJECTION LAMBERT93': '+proj=lcc +lat_1=44 +lat_2=49 +lat_0=46.5 +lon_0=3 +x_0=700000 +y_0=6600000 +ellps=GRS80 +towgs84=0,0,0,0,0,0,0 +units=m +no_defs',
      }

      return defs[canonical] || null
    },

    convertPointToWGS84(point) {
      const lon = Number(point.longitude)
      const lat = Number(point.latitude)
      if (!Number.isFinite(lat) || !Number.isFinite(lon)) return { latitude: lat, longitude: lon }

      const proj4def = this.getWGS84Proj4Def(point.coordinateSystem)
      if (!proj4def) return { latitude: lat, longitude: lon }

      try {
        // proj4 expects [easting/x, northing/y]
        const [wgsLon, wgsLat] = proj4(proj4def, 'WGS84', [lon, lat])
        return { latitude: wgsLat, longitude: wgsLon }
      } catch (e) {
        console.warn(`proj4 conversion failed for coordinateSystem "${point.coordinateSystem}":`, e)
        return { latitude: lat, longitude: lon }
      }
    },

    renderMap() {
      const container = this.$refs.mapContainer
      if (!container) return
      if (this.leafletMap) { try { this.leafletMap.remove() } catch (e) {} this.leafletMap = null; this._markers = []; this._cityMarkers = [] }
      this.leafletMap = L.map(container, { preferCanvas: true })
      addOpenFreeMapLayer(this.leafletMap)

      const rawPoints = this.metadata && this.metadata['sampling points'] ? this.metadata['sampling points'] : []
      const points = rawPoints.map(p => {
        const converted = this.convertPointToWGS84(p)
        return { rawPoint: p, latitude: converted.latitude, longitude: converted.longitude }
      }).filter(p => Number.isFinite(p.latitude) && Number.isFinite(p.longitude))

      const latlngs = []
      this._markers = []
      points.forEach(p => {
        const ll = [p.latitude, p.longitude]
        latlngs.push(ll)
        const marker = L.circleMarker(ll, { radius: 6, color: '#ffffff', weight: 2, fillColor: '#ff6f00', fillOpacity: 0.95 })
          .on('click', () => { this.selectedPoint = p.rawPoint; this.pointDetailsDialog = true })
          .bindTooltip(p.rawPoint.name || '', { direction: 'top' })
          .addTo(this.leafletMap)
        this._markers.push(marker)
      })

      // cities as non-interactive labels
      this._cityMarkers = []
      if (this.showCities && Array.isArray(this.cities)) {
        this.cities.forEach(c => {
          const marker = L.marker([c.latitude, c.longitude], { icon: L.divIcon({ className: 'city-label', html: `<span>${c.name}</span>` }), interactive: false })
          marker.addTo(this.leafletMap)
          this._cityMarkers.push(marker)
        })
      }

      if (latlngs.length > 0) this.leafletMap.fitBounds(L.latLngBounds(latlngs).pad(0.1))
      else this.leafletMap.setView([0, 0], 2)

      const toggleCities = () => { const zoom = this.leafletMap.getZoom(); const show = zoom >= (this.cityLabelThreshold || 6); this._cityMarkers.forEach(cm => { const el = cm.getElement(); if (el) el.style.display = show ? '' : 'none' }) }
                          this.leafletMap.on('zoomend', toggleCities)
                          toggleCities()
    },

    async convertToXML() {
      try{
        let c =  await api.get('/api/data/getXML', { params: { id: this.dataset.id} }).then(response => {
          return response.data.xml
        })
      const serializer = new XMLSerializer()
      const dom = new DOMParser()
      const xml = dom.parseFromString(c, 'text/xml')
      return serializer.serializeToString(xml) 
      } catch (e) {
        console.error('Failed to convert to XML', e)
      }
    },

    convertToBibTeX(json) {
      if (!json || typeof json !== 'object') return ''
      const type = json['type'] || 'dataset'
      const id = json['id'] || `entry${Math.floor(Math.random() * 10000)}`
      let bibtex = `@${type}{${id},\n`
      Object.keys(json).forEach(k => {
        const v = json[k]
        if (v === null || v === undefined) return
        let value = ''
        if (Array.isArray(v)) {
          value = v.map(item => typeof item === 'object' ? JSON.stringify(item) : String(item)).join(' and ')
        } else if (typeof v === 'object') {
          value = JSON.stringify(v)
        } else {
          value = String(v)
        }
        // Escape special characters in BibTeX values
        value = value.replace(/([{}])/g, '\\$1')
        bibtex += `  ${k} = {${value}},\n`
      })
      bibtex += '}'
      return bibtex
    },

    async convertToDublinCore() {
      try{
        let c =  await api.get('/api/data/getDublinCore', { params: { id: this.dataset.id} }).then(response => {
          return response.data.dublinCore
        })
      const serializer = new XMLSerializer()
      const dom = new DOMParser()
      const xml = dom.parseFromString(c, 'text/xml')
      return serializer.serializeToString(xml)     
      } catch (e) {
        console.error('Failed to convert to Dublin Core XML', e)
      }
    },

    prepareMetadataForDownload() {
      if (!this.metadata) return {}
      // deep clone
      let copy = JSON.parse(JSON.stringify(this.metadata))
      if (Array.isArray(copy['author'])) {
        copy['author'] = copy['author'].map(a => {
          const { email, id, ...rest } = a || {}
          return rest
        })
      }
      copy['version'] = this.dataset.version
      copy['DOI'] = this.dataset.doi
      copy['files'] = this.files.map(f => ({ name: f.name}))
      return copy
    },

    async downloadMetadata() {
      this.metadownloadDialog = false
      const idPart = this.dataset && this.dataset.id ? `dataset-${this.dataset.id}` : 'metadata'
      const safeTitle = (this.metadata && this.metadata.title) ? this.metadata.title.replace(/[^a-z0-9-_\.]/gi, '_') : ''

      try {
        if (this.metadataFormat === 'json') {
          const data = buildCleanExport(this.metadata, this.dataset)
          const json = JSON.stringify(data, null, 2)
          if (!json) throw new Error('Failed to download metadata')
          const blob = new Blob([json], { type: 'application/json' })
          const url = URL.createObjectURL(blob)
          const link = document.createElement('a')
          link.download = `${idPart}${safeTitle ? '-'+safeTitle : ''}-metadata.json`
          link.href = url
          document.body.appendChild(link)
          link.click()
          document.body.removeChild(link)
          URL.revokeObjectURL(url)

        } else if (this.metadataFormat === 'xml') {
          const xml = await this.convertToXML()
          if (!xml) throw new Error('Failed to download metadata')
          const blob = new Blob([xml], { type: 'application/xml' })
          const url = URL.createObjectURL(blob)
          const link = document.createElement('a')
          link.download = `${idPart}${safeTitle ? '-'+safeTitle : ''}-metadata.xml`
          link.href = url
          document.body.appendChild(link)
          link.click()
          document.body.removeChild(link)
          URL.revokeObjectURL(url)

        } else if (this.metadataFormat === 'bibtex') {
          const data = this.prepareMetadataForDownload()
          const bibtex = this.convertToBibTeX(data)
          if(!bibtex) throw new Error('Failed to download metadata')
          const blob = new Blob([bibtex], { type: 'application/x-bibtex' })
          const url = URL.createObjectURL(blob)
          const link = document.createElement('a')
          link.download = `${idPart}${safeTitle ? '-'+safeTitle : ''}-metadata.bib`
          link.href = url
          document.body.appendChild(link)
          link.click()
          document.body.removeChild(link)
          URL.revokeObjectURL(url)

        } else if (this.metadataFormat === 'dublin') {
          const dublin = await this.convertToDublinCore()
          if (!dublin) throw new Error('Failed to download metadata')
          const blob = new Blob([dublin], { type: 'application/xml' })
          const url = URL.createObjectURL(blob)
          const link = document.createElement('a')
          link.download = `${idPart}${safeTitle ? '-'+safeTitle : ''}-metadata-dublin.xml`
          link.href = url
          document.body.appendChild(link)
          link.click()
          document.body.removeChild(link)
          URL.revokeObjectURL(url)
        }
        
      } catch (e) {
        console.error('Failed to prepare metadata download', e)
        this.$toast ? this.$toast.error('Failed to download metadata') : this.snackbar.trigger({ message: 'Failed to download metadata', color: 'error' })
      }
    },

    async downloadZIP() {
      if (this.zipLoading) return
      this.zipLoading = true
      this.zipProgress = 0
      this.zipPhase = 'downloading'
      let failed = 0
      try {
        const zip = new JSZip()
        const folder = zip.folder('files')
        const files = Array.isArray(this.files) ? this.files : []
        const queue = files.map((f, i) => ({ f, i }))
        const frac = new Array(files.length).fill(0)
        const update = () => {
          // downloading counts for 0-90%, compressing for the last 10%
          this.zipProgress = Math.round((frac.reduce((a, b) => a + b, 0) / files.length) * 90)
        }

        const worker = async () => {
          while (queue.length) {
            const { f, i } = queue.shift()
            try {
              const resp = await api.get('/api/data/download/', {
                params: { url: f.url, user: this.getEffectiveUserId(), dataset: this.dataset.id, download: true, token: this.$route.query.token },
                responseType: 'arraybuffer',
                onDownloadProgress: (e) => {
                  if (e.total) { frac[i] = e.loaded / e.total; update() }
                }
              })
              folder.file(f.name || 'file', resp.data)
            } catch (err) {
              failed++
              console.warn('Failed to fetch file for ZIP:', f, err)
            } finally {
              frac[i] = 1
              update()
            }
          }
        }
        await Promise.all(Array.from({ length: Math.min(3, files.length) }, worker))

        this.zipPhase = 'compressing'
        const content = await zip.generateAsync(
          { type: 'blob', compression: 'STORE' }, // STORE = no compression, much faster for already-compressed data
          (meta) => { this.zipProgress = 90 + Math.round(meta.percent / 10) }
        )
        const blobUrl = URL.createObjectURL(content)
        const link = document.createElement('a')
        const idPart = this.dataset && this.dataset.id ? `dataset-${this.dataset.id}` : 'dataset'
        const safeTitle = (this.metadata && this.metadata.title) ? this.metadata.title.replace(/[^a-z0-9-_\.]/gi, '_') : ''
        link.download = `${idPart}${safeTitle ? '-'+safeTitle : ''}-files.zip`
        link.href = blobUrl
        document.body.appendChild(link)
        link.click()
        document.body.removeChild(link)
        URL.revokeObjectURL(blobUrl)
        if (failed) this.snackbar.trigger({ message: `${failed} file(s) could not be added to the ZIP`, color: 'warning' })
      } catch (e) {
        console.error('ZIP download failed', e)
        this.$toast ? this.$toast.error('Failed to create ZIP') : this.snackbar.trigger({message: 'Failed to create ZIP', color: 'error'})
      } finally {
        this.zipLoading = false
        this.zipPhase = ''
        this.zipProgress = 0
      }
    },

    cancelDelete() { this.deleteDialog = false; this.deleteMessage = '' },

    async requestOpenAccess(){
      if (!this.altchaPayload) {
        this.snackbar.trigger({ message: 'Please complete the captcha before sending your message.', color: 'error' })
        return
      }
      this.openAccessDialog = false
      if (!this.userRequestEmail || !this.userFullName) {
        if (this.$toast && typeof this.$toast.error === 'function') this.$toast.error('User information is incomplete. Please update your profile with your full name and email.')
        else this.snackbar.trigger({ message: 'Your information is incomplete. Please fill in your full name and email.', color: 'warning' })
        return
      }
      const response = await api.post('/api/data/requestOpenAccess', { datasetId: this.dataset.id, message: this.openAccessMessage, userEmail: this.userRequestEmail, userFullName: this.userFullName, altcha: this.altchaPayload })
      if (response.status === 200) {
        this.snackbar.trigger({ message: 'Successfully sent open access request', color: 'success' })
      }
      else{
        this.snackbar.trigger({ message: 'Failed to send open access request', color: 'error' })
      }
      this.altchaPayload = null
      this.$refs.captchaWidget?.reset?.()
    },
    getEffectiveUserId() {
      if (this.authStore.user?.id) return this.authStore.user.id
      const key = 'ordar_anonymous_token'
      let token = localStorage.getItem(key)
      if (!token) {
        token = (typeof crypto !== 'undefined' && crypto.randomUUID)
          ? crypto.randomUUID()
          : 'anon-' + Math.random().toString(36).slice(2) + Date.now().toString(36)
        localStorage.setItem(key, token)
      }
      return token
    },

    revokeAccess(userId) {
      //Ask the user if they want to remove this access
      if (confirm('Are you sure you want to remove access for this user?')) {
        api.post('/api/data/revokeAccess', { datasetId: this.dataset.id, user: userId }).then(response => {
          if (response.status === 200) {
            this.loadDataset(this.DOI)
            this.manageAccessDialog = false
            this.manageAccess()
            this.snackbar.trigger({ message: 'Access successfully removed', color: 'success' })
          }
          else{
            this.snackbar.trigger({ message: 'Failed to remove access request', color: 'error' })
          }
        })
      }
    }
  },
  unmounted() {
    if (typeof this._boundDocumentClick === 'function') document.removeEventListener('click', this._boundDocumentClick)
    if (this.mapResizeHandler) { window.removeEventListener('resize', this.mapResizeHandler); this.mapResizeHandler = null }
    if (this.lastObjectUrl) { try { URL.revokeObjectURL(this.lastObjectUrl) } catch (e) {} this.lastObjectUrl = null }
    if (this.leafletMap) { try { this.leafletMap.remove() } catch (e) {} this.leafletMap = null }
  },
  mounted() {
    if (typeof this.handleDocumentClick === 'function') {
      this._boundDocumentClick = this.handleDocumentClick.bind(this)
      document.addEventListener('click', this._boundDocumentClick)
    }
    this.currentDOI = this.DOI
    // Ensure anonymous token exists in localStorage for non-logged-in visitors
    this.getEffectiveUserId()
    this.loadDataset(this.DOI)
    this.userRequestEmail=this.userEmail
    this.userFullName=(this.authStore.user.firstname && this.authStore.user.name)
      ? this.authStore.user.firstname + ' ' + this.authStore.user.name
      : ''
  }
}

</script>

<style scoped>
.full-height {
  min-height: calc(100vh - 64px);
}

.left-panel {
  height: 100%;
  overflow-y: auto;
}

.right-panel {
  height: 100%;
  overflow-y: auto;
}

.dataset-details-card,
.files-content-card {
  height: 100%;
  padding: 24px;
}

.dataset-info {
  font-family: Arial, sans-serif;
}

.text-muted {
  color: #424242;
  font-style: italic;
}

.point-details {
  font-family: Arial, sans-serif;
}

.font-mono {
  font-family: 'Courier New', monospace;
  font-weight: 500;
  color: primary;
}

.hover{
  cursor: pointer;
}

.metadata-changed {
  color: #F39200 !important;
  font-weight: 600;
}

.classicColor{
  color: black;
}

.dataset-title {
  display: block;
  width: 100%;
  margin: 0 auto;
  overflow: visible !important;
  text-overflow: clip;
  white-space: normal !important;
  overflow-wrap: anywhere;
  word-break: break-word;
  line-height: 1.3;
}

.stats-btn {
  min-width: 0;
  padding: 0 8px;
  text-transform: none;
  letter-spacing: normal;
}

.stats-btn__content {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  white-space: nowrap;
  font-size: 0.95rem;
}

.stats-btn--static {
  display: inline-flex;
  align-items: center;
  min-height: 36px;
  padding: 0 8px;
  color: inherit;
}

.stats-section + .stats-section {
  margin-top: 20px;
}

.stats-files {
  display: grid;
  gap: 16px;
}

.stats-file {
  padding: 12px;
  border: 1px solid #e0e0e0;
  border-radius: 8px;
}

.stats-list {
  margin-top: 8px;
}

.stats-list__item {
  padding: 4px 0;
}

.dataset-action-col {
  container-type: inline-size;
}

.dataset-action-btn {
  min-width: 0;
}

.dataset-action-btn :deep(.v-btn__content) {
  min-width: 0;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 8px;
}

.dataset-action-btn__label {
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.access-chip {
  height: 100px !important;
  font-size: 2rem !important;
  min-height: 32px;
  padding: 4px 40px !important;
  white-space: nowrap;
}

.doi-chip {
  max-width: 100%;
}
.doi-chip :deep(.v-chip__content) {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

@container (max-width: 220px) {
  .dataset-action-btn__label {
    display: none;
  }

  .dataset-action-btn :deep(.v-btn__prepend) {
    margin-inline-end: 0 !important;
  }
}

@media (max-width: 960px) {
  .left-panel {
    border-right: none;
    border-bottom: 1px solid #e0e0e0;
  }
}
</style>
