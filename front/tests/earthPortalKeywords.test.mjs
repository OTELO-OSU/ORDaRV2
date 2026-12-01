import { after, before, test } from 'node:test'
import assert from 'node:assert/strict'
import { createServer } from 'vite'
import { createPinia, setActivePinia } from 'pinia'

let server
let methods
let pageMethods
let api
let originalGet
let originalPost
let originalWindow
let useDatasetFormFunctions

before(async () => {
  server = await createServer({
    server: { middlewareMode: true },
    appType: 'custom',
    optimizeDeps: { noDiscovery: true },
  })
  methods = (await server.ssrLoadModule('/src/components/DatasetForm.vue')).default.methods
  pageMethods = (await server.ssrLoadModule('/src/views/DatasetFormPage.vue')).default.methods
  useDatasetFormFunctions = (await server.ssrLoadModule('/src/composables/useDatasetFormFunctions.js')).useDatasetFormFunctions
  api = (await server.ssrLoadModule('/src/client/api.js')).default
  originalGet = api.get
  originalPost = api.post
  originalWindow = globalThis.window
  globalThis.window = { location: { pathname: '/data/add' } }
})

after(async () => {
  api.get = originalGet
  api.post = originalPost
  globalThis.window = originalWindow
  await server.close()
})

function form(keywords, verified = []) {
  const context = {
    formData: { keywords, earthPortalKeywords: verified },
    keywordCheckResults: {},
    keywordCheckRequests: {},
    keywordSuggestions: {},
    snackbar: { trigger() {} },
  }
  context.fetchKeywordCheck = methods.fetchKeywordCheck.bind(context)
  return context
}

test('only an EarthPortal exact match updates the saved flag', async () => {
  const context = form(['water', 'custom'])
  api.get = async (_url, { params }) => ({
    data: params.keyword === 'water'
      ? { exactMatch: true, edpApproved: true, score: 1 }
      : { exactMatch: true, edpApproved: false, score: 1 },
  })

  await methods.checkAllKeywordsOnLoad.call(context)
  assert.deepEqual(context.formData.earthPortalKeywords, ['water'])
})

test('editing or removing a keyword removes its old flag', async () => {
  const context = form(['new'], ['old'])
  api.get = async () => ({ data: { exactMatch: false, edpApproved: false, score: 0 } })

  await methods.checkAllKeywordsOnLoad.call(context)
  assert.deepEqual(context.formData.earthPortalKeywords, [])
})

test('a late response cannot flag a changed keyword', async () => {
  const context = form(['water'])
  let resolve
  api.get = () => new Promise(r => { resolve = r })
  const check = context.fetchKeywordCheck(0, 'water')
  context.formData.keywords[0] = 'soil'
  resolve({ data: { exactMatch: true, edpApproved: true, score: 1 } })

  assert.equal(await check, null)
  assert.deepEqual(context.formData.earthPortalKeywords, [])
})

test('a lookup failure preserves the previously saved flag', async () => {
  const context = form(['water'], ['water'])
  api.get = async () => { throw new Error('EarthPortal unavailable') }
  const originalError = console.error
  console.error = () => {}
  try {
    await context.fetchKeywordCheck(0, 'water')
  } finally {
    console.error = originalError
  }
  assert.deepEqual(context.formData.earthPortalKeywords, ['water'])
})

test('editing a dataset restores its saved verification flags', async () => {
  const context = {
    authStore: { user: {} },
    snackbar: { trigger() {} },
    mergeDataset() {},
    createEmptyFormData: pageMethods.createEmptyFormData,
  }
  api.get = async () => ({
    data: { result: { doi: '10.1234/example', metadata: { keywords: ['water', 'custom'], earthPortalKeywords: ['water'] } } },
  })

  await pageMethods.loadDataset.call(context, '1')
  assert.deepEqual(context.formData.keywords, ['water', 'custom'])
  assert.deepEqual(context.formData.earthPortalKeywords, ['water'])
})

test('draft saving sends only flags belonging to the trimmed keyword list', async () => {
  setActivePinia(createPinia())
  let payload
  api.post = async (_url, data) => {
    payload = data
    return { data: {} }
  }
  const context = { authStore: { user: { email: 'test@example.org' } } }
  const formData = await pageMethods.createEmptyFormData.call(context)
  formData.keywords = [' water ', 'custom']
  formData.earthPortalKeywords = ['water', 'deleted']
  const empty = { value: [] }
  const warn = console.warn
  console.warn = () => {}
  try {
    await useDatasetFormFunctions().saveDraft(formData, {
      setSubmitting() {},
      navigateToDataset() {},
      validMethodologyKeywords: empty,
      validMethodologyAcronyms: empty,
      validScientificDomains: empty,
      validMeasurements: empty,
      validSamplingPoints: empty,
    }, true)
  } finally {
    console.warn = warn
  }
  assert.deepEqual(JSON.parse(payload.get('keywords')), ['water', 'custom'])
  assert.deepEqual(JSON.parse(payload.get('earthPortalKeywords')), ['water'])
})
