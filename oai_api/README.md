**Verbs list:**

• Identify : Informations about ordarv2.

  Example: https://beta-ordar.otelo.univ-lorraine.fr/oai?verb=Identify

• ListMetadataFormats : Request the list of possible metadata format.

  Example: https://beta-ordar.otelo.univ-lorraine.fr/oai?verb=ListMetadataFormats

• ListSets : Request the list of sets available on a data warehouse.

  Example: https://beta-ordar.otelo.univ-lorraine.fr/oai?verb=ListSets

• ListIdentifiers : Request the list of identifier that are available.

  Example: https://beta-ordar.otelo.univ-lorraine.fr/oai?verb=ListIdentifiers&metadataPrefix=oai_dc&from=2017-07-01&until=2026-12-12

  arguments:
  from : start date
  until : end date
  metadataPrefix
  set : either parent set or full path (ex: project or project:test-ordarv2)
  resumptionToken

• ListRecords : Returns a list of records corresponding to the different request parameters (dates, set). Per page of 10 documents. Use the resumptionToken to browse all of them.

  Example: https://beta-ordar.otelo.univ-lorraine.fr/oai?verb=ListRecords&metadataPrefix=oai_dc&from=2000-01-01&until=2026-07-01

  arguments:
  from : date de debut
  until : date de fin
  metadataPrefix
  set
  resumptionToken

• GetRecord : Retrieving a given record.

  Example: https://beta-ordar.otelo.univ-lorraine.fr/oai?verb=GetRecord&identifier=10.70113/5RFt-gfsZ&metadataPrefix=oai_dc

  arguments:
  identifier (document id: mandatory)
  metadataPrefix (desired format: mandatory)

**Pagination and resumptionToken:**

• Page size: 10 documents.
• When there are no more results, no new resumptionToken is returned.

**Nginx route:**

• The path /oai is proxy to the oai_api service.

    Example: https://beta-ordar.otelo.univ-lorraine.fr/oai?verb=Identify
