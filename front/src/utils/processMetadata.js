import { useInstitutionStore } from '@/stores/institutionStore'

/**
 * Converts raw dataset metadata into the view-model used by the show page
 * (resolves institution names, groups identifiers, samples...).
 */
export const processMetadata = async (rawMetadata, categories) => {
  const processed = {};
  for (const [key, value] of Object.entries(rawMetadata)) {
    if (key === 'noMeasurement' && value === "false"){
      if(rawMetadata['measurements'] && Array.isArray(rawMetadata['measurements'])) {
        processed["measurements"] = [];
        rawMetadata['measurements'].forEach(measure => {
          processed["measurements"].push({
          nature: measure['nature'],
          abbreviation: measure['abbreviation'],
          unit: measure['unit'],
        });
        });
      }
    } 
    else if (key === 'sampleDateType') {
      if (value === 'date' && rawMetadata['sampleDate'] && Array.isArray(rawMetadata['sampleDate'])) {
        processed["samples"] = [];
        rawMetadata['sampleDate'].forEach(sampleKey => {
          processed["samples"].push({
          sampleDate : new Date(sampleKey).toLocaleDateString(),
        });
        });
      }
      else if (value === 'period' && rawMetadata['samplePeriods'] && Array.isArray(rawMetadata['samplePeriods']) ){
        processed["samples"] = [];
        rawMetadata['samplePeriods'].forEach(sampleKey => {
          processed["samples"].push({
          sampleStartDate : new Date(sampleKey.start).toLocaleDateString(),
          sampleEndDate : new Date(sampleKey.end).toLocaleDateString(),
        });
        });
      }
    }
    else if (key === 'methodologyKeywords') {
      processed['methodology'] = value;
    }
    else if (key === 'methodologyAcronyms'){
      processed['acronyms'] = value;
    }
    else if (key ==='igsn'){
      if (processed['identifiers'] === undefined) processed['identifiers'] = [];
      processed['identifiers'].push({
        type: 'IGSN',
        value: value,
      });
    }
    else if (key === 'swhid'){
      if (processed['identifiers'] === undefined) processed['identifiers'] = [];
      processed['identifiers'].push({
        type: 'SWHID',
        value: value,
      });
    }
    else if (key === 'RAiD'){
      if (processed['identifiers'] === undefined) processed['identifiers'] = [];
      processed['identifiers'].push({
        type: 'RAiD',
        value: value,
      });
    }
    else if (key === 'pidinst') {
      if (processed['identifiers'] === undefined) processed['identifiers'] = [];
      processed['identifiers'].push({
        type: 'PIDInst',
        value: value,
      });
    }
    else if (key ==='grantid'){
      if (processed['identifiers'] === undefined) processed['identifiers'] = [];
      processed['identifiers'].push({
        type: 'GrantId',
        value: value,
      });
    }
    else if (key === 'additionalFields') {
      processed['additionalFields'] = [];
      for (const [additionalKey, additionalValue] of Object.entries(value)) {
        processed['additionalFields'].push({
          name: additionalValue.name,
          value: additionalValue.value,
        });
      }
    }
    else if (key === "samplingPoints"){
      for(const v of value){
        if (v["longitude"] && v['latitude']) {
          if (processed['sampling points'] === undefined) processed['sampling points'] = [];
          processed['sampling points'].push(v);
        }
        else {
          if (processed['nameSamplingPoints'] === undefined) processed['nameSamplingPoints'] = [];
          processed['nameSamplingPoints'].push(v);
        }
      }
    }
    else if (key ==="auteur"){
      processed['author'] = [];
      processed['institutions'] = processed['institutions'] || [];
      for (const [id,author] of Object.entries(value)) {
        processed['author'].push({
          firstname: author.firstname,
          lastname: author.lastname,
          orcid: author.orcid,
          id: author.id
        });
        // fetch institution name
        let inst = ''
        try {
          if (author.institution) {
            const store = useInstitutionStore()
            inst = await store.fetchNameById(author.institution, true)
          }
        } catch (e) {
          console.error('Failed to fetch institution name or ROR ID', e)
          inst = [author.institution || '', '']
        }
        if (inst && inst!='') {
          processed['institutions'].push({name:inst[0], ror:inst[1]})
        }
        processed['author'][processed['author'].length - 1].institution = {name:inst[0], ror:inst[1]}
      }
    }
    else if (key === 'contributors' && Array.isArray(value)) {
      processed['contributors'] = [];
      processed['institutions'] = processed['institutions'] || [];
      for (const [id,contributor] of Object.entries(value)) {
        processed['contributors'].push({
          firstname: contributor.firstname,
          lastname: contributor.lastname,
          orcid: contributor.orcid,
          id: contributor.id,
          type: contributor.type || []
        });
        // fetch institution name
        let inst = ''
        try {
          if (contributor.institution) {
            const store = useInstitutionStore()
            inst = await store.fetchNameById(contributor.institution, true)
          }
        } catch (e) {
          console.error('Failed to fetch institution name or ROR ID', e)
          inst = [contributor.institution || '', '']
        }
        if (inst && inst!='') {
          processed['institutions'].push({name:inst[0], ror:inst[1]})
        }
        processed['contributors'][processed['contributors'].length - 1].institution = {name:inst[0], ror:inst[1]}
      }
    }
    else if (['measurements' , 'sampleDate', 'samplePeriodStart', 'samplePeriodEnd'].includes(key)) { 
      continue;
    }
    else if (key === 'fundings' && Array.isArray(value)) {
      const store = useInstitutionStore()
      processed['fundings'] = await Promise.all(value.map(async (fid) => {
        if (!fid) return ''
        try {
          const inst = await store.fetchNameById(fid, true)
          return {name: inst[0],
            ror: inst[1]
          }
        } catch (e) {
          console.error('Failed to fetch funding name', e)
          return fid
        }
      }))
    } else if (key === 'publisher' && value) {
      try {
        const store = useInstitutionStore()
        const inst = await store.fetchNameById(value, true)
        processed['publisher'] = {
          name: inst[0],
          ror: inst[1]
        }
      } catch (e) {
        console.error('Failed to fetch publisher name', e)
        processed['publisher'] = value
      }
    } else {
      processed[key] = value;
    }
  }

  processed['scientificDomain'] = categories
  // Keep only unique institutions in the list
  processed['institutions']=[...new Map(processed['institutions'].map(item => [item.ror, item])).values()];
  return processed;
}
