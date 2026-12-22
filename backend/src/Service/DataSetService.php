<?php
namespace App\Service;

use Doctrine\ORM\EntityManagerInterface;
use App\Entity\Dataset;
use App\Entity\DatasetTokenAccess;
use App\Entity\DatasetVersioning;
use App\Entity\OutboxMessage;
use App\Repository\CategoryRepository;
use App\Exception\DuplicateDatasetTitleException;
use App\Exception\DuplicateDatasetFilenameException;
use App\Exception\DuplicateDatasetTitleAndFilenameException;
use App\Exception\InternalErrorException;
use App\Exception\CategoryNotFoundException;
use DateTimeImmutable;
use App\Entity\User;
use App\Entity\Category;
use App\Exception\FailedToCreateDataset;
use App\Exception\UserNotFoundException;
use App\Repository\DatasetRepository;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Psr\Log\LoggerInterface;
use FOS\ElasticaBundle\Finder\PaginatedFinderInterface;
use Elastica\Query\BoolQuery;
use Elastica\Query\Term;
use Elastica\Query;
use App\Service\MailService;
use App\Service\SearchService;
use App\Service\DataciteRegistrar;
use RuntimeException;
use SimpleXMLElement;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use App\Service\EmbeddingTokenService;
use App\Service\OutBoxStatusUpdater;
use Symfony\Component\Messenger\MessageBusInterface;
use App\Message\RegisterDataciteMessage;
use App\Message\SendDatasetMailMessage;
use App\Message\NotifySubscribersMessage;
use App\Message\UpdateEmbeddingMessage;
use App\Message\UpdateDataciteMessage;
use Symfony\Component\Security\Core\Exception\AuthenticationException;

/**
 * DataSetService - Business logic for dataset creation, metadata processing, and embedding generation
 *
 * Public Methods:
 * - createDatasetFromData()  : Create and persist a new Dataset from submitted data
 * - CreateDraft()            : Build a Dataset entity from input array without final persist
 * - updateDenseVector()      : Request and update the dataset dense vector (embedding)
 * - updateDraft()            : Update an existing draft Dataset with new data
 * - addVersion()             : Add a new version to an existing Dataset
 * - addCitationVersion()     : Add a new version to an existing Dataset after finding a new citation doi
 * - generateXML()            : Generate DataCite XML metadata for a dataset
 * - generateDublinCore()     : Generate Dublin Core XML metadata for a dataset
 * - deleteRequest()          : Send a dataset deletion request notification
 * - delete()                 : Deactivate (soft-delete) a dataset: archive it, hide the DOI on DataCite
 * - review()                 : Submit a review decision (approve/reject) for a dataset
 * - fetchReview()            : Fetch datasets assigned for review by a specific reviewer
 * - fetchDetails()           : Fetch review details for one dataset and reviewer
 * - grantAccess()            : Grant access token permissions to a user for restricted datasets
 * - notifySubscribers()      : Notify author/category subscribers after dataset publication
 * - updateDataciteVersion()  : Update DataCite metadata for versioned datasets
 * - modifyDataciteVersion()  : Update DataCite version relationships between datasets
 * - createAccessToken()      : Create a new access token for a dataset
 * - sendDatacite()           : Register dataset metadata with the DataCite API
 * - checkTokenAccess()       : Check if the provided token grants access to the specified dataset.
 * - countPendingReviews()    : Count the number of pending reviews for a given user
 * - rotateToken()            : Rotate an existing access token for a dataset, invalidating the old one
 * 
 * Private Methods:
 * - ensureRegistered                 : Ensure a dataset DOI is registered and findable on DataCite
 * - metadataToText()                 : Convert structured metadata into plain text for embeddings
 * - createMetadata()                 : Normalize and extract metadata, user, and metadata vector
 * - generateDOI()                    : Generate a unique DOI identifier for a dataset
 * - saveDraft()                      : Persist a Dataset as a draft and return its id
 * - versionType()                    : Determine if a version is major or minor
 * - nextVersion()                    : Calculate the next version string based on the current version and type
 * - getJsonMetadata()                : Build JSON metadata structure from a Dataset entity
 * - toISO639()                       : Convert language name to ISO 639 code
 * - getLicenseInfo()                 : Retrieve license URL and identifier by name
 * - getStorageSubDirFromDoi()        : Determine the storage subdirectory for uploaded files based on DOI
 * - defaultMetadataVector()          : Generate a default metadata vector of fixed dimensions
 * - ensureMetadataVectorDimensions() : Validate and normalize metadata vector dimensions
 * - getUploadDirForDoi()             : Get the absolute upload directory path for a given dataset DOI
 * - getUploadUrlForFile()            : Get the upload URL for a file based on its DOI and saved name
 * - resolveDocEntryPath()            : Resolve the absolute file path for a document entry, checking both 'url' and 'saved' fields
 * - uploadedFileMatchesExisting()    : Check if an uploaded file matches an existing document entry by comparing original names, file sizes, and SHA-256 hashes
 * - removeDirectoryRecursively()     : Recursively remove a directory and all its contents
 * - parseNamedStrings()              : Parse an array of named strings into a normalized format
 * - convertToWgs84()                 : Convert coordinates to WGS84 format
 * - sanitizeDoiSegment()             : Strip characters that could allow a crafted DOI to escape the intended upload directory
 * - safeMkdir()                      : Create a directory with restrictive permissions (0750), recursively
 * - secureChmodFile()                : Apply restrictive permissions (0640) to a stored file
 * - validateUploadedFile()           : Validate an uploaded file's extension/MIME pairing and size
 * - assertFileCountWithinQuota()     : Enforce the maximum number of files allowed per dataset
 * - importDocEntryExists()           : Verify that a document entry referenced via `importDoc` genuinely exists on disk within the dataset's upload directory
 * - assertNoEmbeddedCode()           : Lightweight content scan to reject text-based/document files containing embedded script/code signatures
 * - generateStoredFileName()         : Generate a unique file name for the uploaded file
 * - securePersistUploadedFile()      : Validate, move, scan, and lock down permissions for an uploaded file
 * - createMetadataWithoutEmbedding() : Create metadata and user associations from input data without generating embeddings
 * - buildOutboxEvents()              : Build an array of OutboxMessage entities based on the dataset and the specified mode
 * - toMessage()                      : Convert an OutboxMessage entity into a specific message object for dispatching
 * - dispatchOutboxEvents()           : Dispatch an array of OutboxMessage entities to the message bus
 * - buildSingleOutboxEvent()         : Build a single OutboxMessage entity for a specific event type and payload
 * - getMetadataValue()               : Fetch a metadata field, enforcing presence when required — unless its a draft
 * 
 * Features:
 * - Create and manage dataset drafts and published records
 * - Automatic category lookup/creation from scientificDomains
 * - File upload handling and storage under the project files/ directory
 * - Metadata normalization and conversion to text for embedding generation
 * - Dense vector (embedding) generation via external embedding service
 * - Duplicate detection (title/filename) using FOSElastica/Elasticsearch queries
 * - Versioning support and update flows for drafts and published datasets
 * - DataCite XML and Dublin Core XML metadata export
 * - DOI generation and DataCite API registration
 * - Review workflow with reviewer assignment and status tracking
 * - Subscriber notifications on dataset publication
 * - Access grant flow for restricted datasets using tokenized permissions
 * - Doctrine ORM persistence and comprehensive error/exception handling
 * - Outbox event generation for asynchronous processing of notifications and external API calls
 * - Integration with Symfony Messenger for background tasks (email, DataCite updates, embedding updates)
 * - Security hardening: file type validation, size limits, directory confinement, and content scanning to prevent malicious uploads
 *
 * Data Processing:
 * - Extracts metadata fields (title, description, authors, institutions, references, etc.)
 * - Maps scientificDomains to Category entities (find-or-create)
 * - Adds category names into metadata for Elasticsearch faceting
 * - Builds a metadata text representation for embedding requests
 * - Calls external embedding service and stores returned dense vector
 * - Handles file saving, records original and stored filenames in doc metadata
 * - Sets and updates creation/update timestamps and associates users when present
 *
 * External Dependencies:
 * - Embedding Service: configurable URL (default: http://embedding:8001/embed)
 * - Elasticsearch: FOSElasticaBundle used for indexing and duplicate checks
 * - DataCite API: DOI registration and metadata management
 * - Database: Doctrine ORM (PostgreSQL typical)
 */
class DataSetService
{
    private const METADATA_VECTOR_DIMENSIONS = 384;

    // --- Security hardening constants ---
    private const MAX_FILES_PER_DATASET = 50;
    private const DIR_PERMISSIONS = 0750;
    private const FILE_PERMISSIONS = 0640;
    private const MAX_ID_COLLECTIONSIZE = 1000; // Maximum number of IDs to process in a single batch for certain operations

    // Single source of truth: extension => list of accepted MIME types.
    // A file is only accepted if BOTH its extension and its detected MIME type
    // belong to the SAME entry below (no independent, mismatched allow-lists).
    private const ALLOWED_FILE_TYPES = [
        'zip'  => ['application/zip', 'application/x-zip-compressed'],
        'tar'  => ['application/x-tar'],
        'pdf'  => ['application/pdf'],
        'csv'  => ['text/csv', 'text/plain'],
        'txt'  => ['text/plain'],
        'json' => ['application/json', 'text/plain'],
        'xml'  => ['application/xml', 'text/xml'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        'xls'  => ['application/vnd.ms-excel'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
        'doc'  => ['application/msword'],
        'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation'],
        'ppt'  => ['application/vnd.ms-powerpoint'],
        'png'  => ['image/png'],
        'jpg'  => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
    ];

    private EntityManagerInterface $em;
    private HttpClientInterface $httpClient;
    private LoggerInterface $logger;
    private CategoryRepository $categoryRepository;
    private PaginatedFinderInterface $finder;
    private DatasetRepository $datasetRepository;
    private MailService $mailService;
    private SearchService $searchservice;
    private EmbeddingTokenService $embeddingTokenService;
    private MessageBusInterface $bus;
    private OutBoxStatusUpdater $outboxStatus;

    private \Elastica\Client $client;

    public function __construct(
        EntityManagerInterface $entityManager,
        HttpClientInterface $httpClient,
        LoggerInterface $logger,
        CategoryRepository $categoryRepository,
        PaginatedFinderInterface $finder,
        MailService $mailService,
        SearchService $searchService,
        EmbeddingTokenService $embeddingTokenService,
        MessageBusInterface $bus,
        OutBoxStatusUpdater $outboxStatus,
        \Elastica\Client $client,
        private DataciteRegistrar $registrar,
        private readonly ?EarthPortalAnnotatorService $earthPortal = null,
    ) {
        $this->em = $entityManager;
        $this->httpClient = $httpClient;
        $this->logger = $logger;
        $this->embeddingTokenService = $embeddingTokenService;
        $this->categoryRepository = $categoryRepository;
        $this->finder = $finder;
        $this->logger = $logger;
        $this->datasetRepository = $this->em->getRepository(Dataset::class);
        $this->mailService = $mailService;
        $this->searchservice = $searchService;
        $this->bus = $bus;
        $this->outboxStatus = $outboxStatus;
        $this->client = $client;
    }


    /**
     * Derive a filesystem-safe storage subdirectory name from a DOI.
     * 
     * @param string $doi The dataset DOI
     * @return string The storage subdirectory path for uploaded files
     */
    private function getStorageSubDirFromDoi(string $doi): string
    {
        if (str_contains($doi, '..') || str_contains($doi, '\\')) {
            $this->logger->error('Invalid DOI for storage path: ' . $doi);
            throw new InternalErrorException();
        }
        if (str_contains($doi, 'DRAFT')){
            $endPath = str_replace('-', '/', $doi);
        }
        else{
            $endPath = $doi;
        }
        return $_ENV['UPLOAD_DIR'] . DIRECTORY_SEPARATOR . $endPath; // Use dataset DOI as subdirectory for file uploads
    }

    /**
     * Create a directory with restrictive permissions (0750), recursively.
     * 
     * @param string $dir The directory path to create
     */
    private function safeMkdir(string $dir): void
    {
        if (is_dir($dir)) {
            return;
        }
        if (!mkdir($dir, self::DIR_PERMISSIONS, true) && !is_dir($dir)) {
            $this->logger->error('Failed to create directory: ' . $dir);
            throw new InternalErrorException();
        }
        @chmod($dir, self::DIR_PERMISSIONS);
    }

    /**
     * Apply restrictive permissions (0640) to a stored file.
     * 
     * @param string $path The file path to secure
     */
    private function secureChmodFile(string $path): void
    {
        @chmod($path, self::FILE_PERMISSIONS);
    }

    /**
     * Validate an uploaded file's extension/MIME pairing (single allow-list)
     * and its size. Throws a generic exception on any violation; full detail
     * is only ever logged.
     *
     * @param UploadedFile $file The uploaded file to validate
     * @return string the validated, lowercased extension
     */
    private function validateUploadedFile(UploadedFile $file): string
    {
        $extension = strtolower($file->getClientOriginalExtension());
        $mimeType = $file->getMimeType();
        $size = $file->getSize();

        if ($size === false || $size <= 0 ) {
            $this->logger->error(sprintf(
                'Rejected upload "%s": size %s exceeds limit or is invalid',
                $file->getClientOriginalName(),
                var_export($size, true)
            ));
            throw new InternalErrorException();
        }

        if (!isset(self::ALLOWED_FILE_TYPES[$extension]) || !in_array($mimeType, self::ALLOWED_FILE_TYPES[$extension], true)) {
            $this->logger->error(sprintf(
                'Rejected upload "%s": extension "%s" / mime "%s" not an allowed pairing',
                $file->getClientOriginalName(),
                $extension,
                (string) $mimeType
            ));
            throw new InternalErrorException();
        }

        return $extension;
    }

    /**
     * Enforce the maximum number of files allowed per dataset.
     * 
     * @param int $currentCount The current number of files in the dataset
     * @param int $incomingCount The number of files being uploaded in the current batch
     * @throws \RuntimeException if the total exceeds the maximum allowed
     */
    private function assertFileCountWithinQuota(int $currentCount, int $incomingCount): void
    {
        if (($currentCount + $incomingCount) > self::MAX_FILES_PER_DATASET) {
            $this->logger->error(sprintf(
                'Rejected upload batch: %d existing + %d incoming exceeds max of %d files per dataset',
                $currentCount,
                $incomingCount,
                self::MAX_FILES_PER_DATASET
            ));
            throw new InternalErrorException();
        }
    }

    /**
     * Lightweight content scan: rejects text-based/document files containing
     * embedded script/code signatures (PHP tags, <script>, shebangs, etc.).
     * Skipped for ZIP archives and binary image formats, where byte sequences
     * can coincidentally match text signatures. ZIP contents are not scanned.
     *
     * @throws \RuntimeException if suspicious content is found or the file can't be read
     */
    private function assertNoEmbeddedCode(string $filePath, string $originalName): void
    {
        // Raw binary bytes cannot reliably be scanned for text signatures.
        // The extension and detected MIME type are validated before this call.
        $binaryExtensions = ['zip', 'png', 'jpg', 'jpeg', 'gif', 'webp'];
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if (in_array($extension, $binaryExtensions, true)) {
            return;
        }

        $maxScanBytes = 5 * 1024 * 1024;
        $size = @filesize($filePath);
        if ($size === false) {
            $this->logger->error('Unable to read file for content scan: ' . $originalName);
            throw new InternalErrorException();
        }

        $fp = @fopen($filePath, 'rb');
        if ($fp === false) {
            $this->logger->error('Unable to read file for content scan: ' . $originalName);
            throw new InternalErrorException();
        }

        $content = fread($fp, min($size, $maxScanBytes));
        fclose($fp);

        if ($content === false) {
            $this->logger->error('Unable to read file for content scan: ' . $originalName);
            throw new InternalErrorException();
        }

        // Signatures long/specific enough to avoid random false positives in
        // arbitrary byte streams. Removed overly short/generic ones (e.g. "<%").
        $signatures = [
            '<?php',
            '<?=',
            '<script',
            'javascript:',
            '#!/bin/',        // narrowed shebang: full interpreter path, not bare "#!/"
            'eval(base64_decode',
            'passthru(',
            'shell_exec(',
            'system(',
            'proc_open(',
        ];

        $lowerContent = strtolower($content);
        foreach ($signatures as $sig) {
            if (str_contains($lowerContent, strtolower($sig))) {
                $this->logger->error(sprintf(
                    'Rejected upload "%s": embedded code signature "%s" found in file content',
                    $originalName,
                    $sig
                ));
                @unlink($filePath);
                throw new InternalErrorException();
            }
        }
    }

    /**
     * Generate a unique file name for the uploaded file.
     *
     * @param UploadedFile $file The uploaded file
     * @param string $extension The file extension
     * @return string The generated file name
     */
    private function generateStoredFileName(UploadedFile $file, string $extension): string
    {
        $baseName = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);
        return $baseName . '_' . uniqid() . '.' . $extension;
    }

    /**
     * Validate, move, scan, and lock down permissions for an uploaded file in
     * one place. Returns the stored (random) file name to record in doc metadata.
     * 
     * @param UploadedFile $file The uploaded file to persist
     * @param string $targetDir The target directory to move the file into
     * @return string The stored file name for the uploaded file
     */
    private function securePersistUploadedFile(UploadedFile $file, string $targetDir): string
    {
        $extension = $this->validateUploadedFile($file);
        $storedName = $this->generateStoredFileName($file, $extension);

        try {
            $file->move($targetDir, $storedName);
        } catch (\Exception $e) {
            $this->logger->error('Failed to move uploaded file "' . $file->getClientOriginalName() . '": ' . $e->getMessage());
            throw new InternalErrorException();
        }

        $storedPath = rtrim($targetDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $storedName;
        $this->secureChmodFile($storedPath);

        // Fail closed: any AV problem removes the file and aborts.
        $this->assertNoEmbeddedCode($storedPath, $file->getClientOriginalName());

        return $storedName;
    }
    
    /**
     * Verify that a document entry referenced via `importDoc` genuinely exists
     * on disk, inside the given dataset's own upload directory (realpath +
     * confinement check), before it is attached to the dataset. This prevents
     * a client from claiming an arbitrary 'saved' name to link to files it does
     * not own or that do not exist.
     * 
     * @param string $doi The dataset DOI
     * @param string $savedFileName The 'saved' filename from the importDoc entry
     * @return bool True if the file exists and is readable within the dataset's upload directory, false otherwise
     */
    private function importDocEntryExists(string $doi, string $savedFileName): bool
    {
        if ($savedFileName === '' || str_contains($savedFileName, '/') || str_contains($savedFileName, '\\') || str_contains($savedFileName, '..')) {
            return false;
        }

        try {
            $datasetDir = $this->getUploadDirForDoi($doi);
        } catch (\Throwable $e) {
            $this->logger->error('importDoc validation failed to resolve dataset directory: ' . $e->getMessage());
            return false;
        }

        $uploadRoot = realpath(rtrim($_ENV['UPLOAD_DIR'], DIRECTORY_SEPARATOR));
        $candidatePath = rtrim($datasetDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $savedFileName;
        $realCandidate = realpath($candidatePath);

        if ($uploadRoot === false || $realCandidate === false) {
            return false;
        }

        if (!str_starts_with($realCandidate . DIRECTORY_SEPARATOR, $uploadRoot . DIRECTORY_SEPARATOR)) {
            $this->logger->error('importDoc entry resolved outside upload root, rejected: ' . $candidatePath);
            return false;
        }

        return is_file($realCandidate) && is_readable($realCandidate);
    }

    /**
     * Create and persist a new published Dataset from submitted form data.
     * Handles category assignment, file uploads, metadata extraction, embedding generation,
     * duplicate detection, DOI generation, and DataCite registration.
     * Falls back to saving as draft on any error to prevent data loss.
     *
     * @param array $data Associative array of dataset fields, files, and metadata
     * @param int $id The ID of the user creating the dataset
     * @return Dataset The persisted dataset entity with DOI assigned
     * @throws DuplicateDatasetTitleException If a dataset with the same title exists
     * @throws DuplicateDatasetFilenameException If a dataset with the same filename exists
     * @throws DuplicateDatasetTitleAndFilenameException If both title and filename are duplicates
     * @throws \RuntimeException On file upload, DOI generation, or DataCite submission failure
     */
    public function createDatasetFromData(array $data, int $id): Dataset
    {
        $dataset = new Dataset();
        $dataset->setCreatedAt(isset($data['createdAt']) ? new DateTimeImmutable($data['createdAt']) : new DateTimeImmutable());
        $dataset->setUpdatedAt(new DateTimeImmutable());
        $dataset->setReviewed(false); // New datasets are not reviewed by default

        try{
            // Extract and set categories (scientificDomains)
            if (isset($data['scientificDomains']) && is_array($data['scientificDomains'])) {
                foreach ($data['scientificDomains'] as $categoryId) {
                    if (!empty($categoryId)) {
                        // Find or create category
                        $category = $this->categoryRepository->findOneBy(['id' => $categoryId]);
                        if (!$category) {
                            $this->logger->error('Category not found for ID: ' . $categoryId);
                            throw new CategoryNotFoundException();
                        }
                        $dataset->addCategory($category);
                    }
                }
            }

            // Merge files from both 'datasetFiles' and 'doc' fields
            $allFiles = [];
            if (isset($data['datasetFiles']) && is_array($data['datasetFiles'])) {
                $allFiles = array_merge($allFiles, $data['datasetFiles']);
            }
            if (isset($data['doc']) && is_array($data['doc'])) {
                $allFiles = array_merge($allFiles, $data['doc']);
            }

            // Validate all uploaded files up front (extension+mime pairing, size) and the batch quota
            $incomingUploadCount = 0;
            foreach ($allFiles as $file) {
                if ($file instanceof \Symfony\Component\HttpFoundation\File\UploadedFile) {
                    $this->validateUploadedFile($file); // throws generic RuntimeException on failure
                    $incomingUploadCount++;
                }
            }
            $this->assertFileCountWithinQuota(0, $incomingUploadCount);
            // Generate DOI for the dataset
            if (isset($data['doi'])) {
                $doi = $data['doi'];
            } else {
                $doi = $this->generateDOI();
            }
            $dataset->setDoi($doi);

            // Re-validate every `importDoc` reference: the file must actually exist inside this
            // dataset's own upload directory before we attach it. A client cannot import an
            // arbitrary or nonexistent saved-file reference.
            if (isset($data['importDoc']) && is_array($data['importDoc'])) {
                foreach ($data['importDoc'] as $docEntry) {
                    if (isset($docEntry['original']) && isset($docEntry['saved'])) {
                        if ($this->importDocEntryExists($dataset->getDoi(), $docEntry['saved'])) {
                            $dataset->addDocFile($docEntry['original'], $docEntry['saved']);
                        } else {
                            $this->logger->error('Rejected importDoc entry that does not exist in dataset directory: ' . json_encode($docEntry));
                        }
                    }
                }
            }

            if (!empty($allFiles)) {
                $uploadDir = $this->getUploadDirForDoi($dataset->getDoi());
                $this->safeMkdir($uploadDir);
                foreach ($allFiles as $file) {
                    if ($file instanceof \Symfony\Component\HttpFoundation\File\UploadedFile) {
                        $originalName = $file->getClientOriginalName();
                        try {
                            $storedName = $this->securePersistUploadedFile($file, $uploadDir);
                            $dataset->addDocFile($originalName, $storedName);
                            $dataset->setUpdatedAt(new DateTimeImmutable());
                        } catch (\Exception $e) {
                            $this->logger->error('Failed to upload file "' . $originalName . '": ' . $e->getMessage());
                            throw new InternalErrorException();
                        }
                    }
                }
            }

            // Create dataset metadata from $data array
            [$metadata, $user] = $this->createMetadataWithoutEmbedding($data);
            $this->syncContributors($dataset, $metadata);
            if ($user) {
                foreach ($user as $u) {
                    // Add user to the many-to-many relationship
                    if ($u instanceof User) {
                        $dataset->addUser($u);
                    }
                }
            }

            // Add category names to metadata for Elasticsearch indexing
            if ($dataset->getCategories()->count() > 0) {
                $categoryIds = array_map(fn($cat) => $cat->getId(), $dataset->getCategories()->toArray());
                $metadata['category'] = $categoryIds;
            }

            $dataset->setMetadata($metadata);
            $dataset->setMetadataVector($this->defaultMetadataVector()); // Set default metadata vector; embedding will be generated later

            $exception = false;
            // Check for duplicate title using Elasticsearch
            if (isset($metadata['title'])) {
                $boolQuery = new BoolQuery();
                $boolQuery->addFilter(new Term(['metadata.title' => $metadata['title']]));
                $query = new Query($boolQuery);
                $query->setSize(1);

                $results = $this->finder->find($query);
                if (count($results) > 0) {
                    $exception = true;
                }
            }

            if ($exception) {
                $newId = $this->saveDraft($dataset); // Save as draft if title is duplicate
                throw new DuplicateDatasetTitleException('DRAFT-' . $newId);
            }
            
            // Set version to v1 since its the first time we save it and there are no duplicates. If there are duplicates, we save as draft with v0 and let user update it.
            $dataset->setVersion("v1");

        } catch (\Exception $e) {
            if ($e instanceof DuplicateDatasetTitleException) {
                throw $e; // Re-throw known duplicate title exception
            }
            $this->logger->error('Error creating dataset: ' . $e->getMessage());
            try {
                $id = $this->saveDraft($dataset);
            } catch (\Throwable $inner) {
                $this->logger->error('Failed to save draft after error: ' . $inner->getMessage());
                $id = null;
            }
            throw new FailedToCreateDataset($id);
        }

        try{
            $this->em->persist($dataset);
            $this->em->flush();
        }catch (\Exception $e) {
            $this->logger->error('Error saving dataset: ' . $e->getMessage());
            throw new FailedToCreateDataset($dataset->getId());
        }

        try{
            $outboxEvents = $this->buildOutboxEvents($dataset, 'create', null, $id);
            foreach ($outboxEvents as $event) {
                $this->em->persist($event);
            }
            $this->em->flush();

            $this->dispatchOutboxEvents($outboxEvents);
            return $dataset;
        }catch (\Exception $e) {
            throw new \Exception('Failed to create outbox events for dataset: ' . $e->getMessage());
        }
    }

    private function normalizePersonNames(array $person): array
    {
        foreach (['name', 'lastname', 'firstname'] as $field) {
            if (array_key_exists($field, $person)) {
                $person[$field] = $this->normalizePersonName((string) $person[$field]);
            }
        }

        return $person;
    }

    private function syncContributors(Dataset $dataset, array $metadata): void
    {
        foreach ($dataset->getContributors()->toArray() as $contributor) {
            $dataset->removeContributor($contributor);
        }

        foreach ($metadata['contributors'] ?? [] as $contributor) {
            $email = is_array($contributor) ? ($contributor['email'] ?? null) : null;
            if (!is_string($email) || trim($email) === '') {
                continue;
            }

            $user = $this->em->getRepository(User::class)->findOneBy(['email' => trim($email)]);
            if ($user instanceof User) {
                $dataset->addContributor($user);
            }
        }
    }

    private function normalizePersonName(string $name): string
    {
        $name = mb_strtolower(trim($name));

        return $name === ''
            ? ''
            : mb_strtoupper(mb_substr($name, 0, 1)) . mb_substr($name, 1);
    }

    /**
     * Create metadata and user associations from input data without generating embeddings.
     * 
     * @param array $data The input data array containing metadata fields
     * @return array An array containing the metadata and associated users
     */
    private function createMetadataWithoutEmbedding(array $data): array
    {
        $metadata = [];
        $user = [];

        foreach ($data as $key => $value) {
            // Skip fields that are handled separately
            if ($key === "scientificDomains" || $key == 'importDoc' || $key === "datasetFile" || $key === "datasetFiles" || $key === "datasetFileOld" || $key === "datasetFileOldList" || $key === "keywordUris" || $key ==="id") {
                continue;
            }
            // Handle authors
            if ($key === "authors" && is_array($value)) {
                $metadata['auteur'] = array_map(
                    fn ($author) => is_array($author) ? $this->normalizePersonNames($author) : $author,
                    $value
                );
                foreach ($value as $authorIndex => $author) {
                    if (is_array($author) && isset($author['email'])) {
                        if (!str_contains($author['email'], '*')){
                            $user_ent = $this->em->getRepository(User::class)->findOneBy(['email' => $author['email']]);
                            if ($user_ent) {
                                $user[] = $user_ent;
                                $metadata['auteur'][$authorIndex]['email'] = $user_ent->getEmail();
                            }
                        }
                        else {
                            if ($author['orcid'] !== ''){
                                $user_ent = $this->em->getRepository(User::class)->findOneBy(['orcid_sub' => $author['orcid']]);
                            }
                            else {
                                $user_ent = $this->em->getRepository(User::class)->findOneBy(
                                    ['name' => $author['lastname'], 
                                    'firstname' => $author['firstname']]);
                            }
                            if (!is_array($user_ent) && $user_ent) {
                                $user[] = $user_ent;
                                $metadata['auteur'][$authorIndex]['email'] = $user_ent->getEmail();
                            }
                            elseif(is_array($user_ent)){
                                // if array keep only user with right institution
                                $filtered = array_filter($user_ent, function($u) use ($author) {
                                    return $u->getInstitution() === $author['institution'];
                                });
                                if (count($filtered) === 1) {
                                    $selectedUser = reset($filtered);
                                    $user[] = $selectedUser;
                                    $metadata['auteur'][$authorIndex]['email'] = $selectedUser->getEmail();
                                } else {
                                    throw new RuntimeException("Multiple users found", 404);
                                }
                            }
                            else{
                                throw new RuntimeException("author not find as user", 404);
                            }
                        }
                    }
                }
            } elseif ($key === "contributors" && is_array($value)) {
                $metadata['contributors'] = array_map(
                    fn ($contributor) => is_array($contributor) ? $this->normalizePersonNames($contributor) : $contributor,
                    $value
                );
            } elseif ($key === "fundings"){
                $metadata['fundings'] = $value;
            } elseif ($key === "earthPortalKeywords") {
                $metadata[$key] = $value;
            } elseif( $key === "keywords"){
                $metadata['keywords'] = $this->parseNamedStrings($value);
            } elseif (is_array($value)) {
                // Handle arrays and objects
                $metadata[$key] = $value;
            } elseif ($value !== null && $value !== "") {
                // Handle scalar values (strings, booleans, etc.)
                $metadata[$key] = $value;
            } 
        }
        $this->normalizeEarthPortalKeywords($metadata);
        // If embargo date is not explicitly set and access type is Open, set embargo date to now for datacite available date
        if(in_array('embargoDate', array_keys($metadata))){
            if($metadata['accessType'] === 'Open'){
                $metadata['embargoDate'] = (new DateTimeImmutable())->format('Y-m-d');
            }
        }

        return  [$metadata, $user];
    }

    /**
     * Build an array of OutboxMessage entities based on the dataset and the specified mode.
     * 
     * @param Dataset $dataset The dataset entity for which to build outbox events
     * @param string $mode The mode of operation ('create', 'submit', 'version.major', 'version.minor')
     * @param string|null $linkedDoi The DOI of the linked dataset for versioning (if applicable)
     * @param int|null $actingUserId The ID of the user performing the action (if applicable)
     * @param bool $firstAuthorOnly Whether to notify only the first author (default: false)
     * @return OutboxMessage[] An array of OutboxMessage entities to be persisted and dispatched
     * @throws InternalErrorException if an unknown mode is provided
     */
    private function buildOutboxEvents(Dataset $dataset, string $mode = 'create', ?string $linkedDoi = null, ?int $actingUserId = null, bool $firstAuthorOnly = false): array
    {
        $doi = $dataset->getDoi();
        $now = new DateTimeImmutable();

        $make = function(string $type, array $payload) use ($doi, $now): OutboxMessage {
            $outboxMessage = new OutboxMessage();
            $outboxMessage->setAggregateType('dataset');
            $outboxMessage->setAggregateId($doi);
            $outboxMessage->setType($type);
            $outboxMessage->setPayload($payload);
            $outboxMessage->setCreatedAt($now);
            return $outboxMessage;
        };

        return match ($mode) {
            'create' => [
                $make('datacite.register',  ['doi' => $doi]),
                $make('mail.creation',      ['doi' => $doi, 'isNewVersion' => false, 'userId' => $actingUserId]),
                $make('notify.subscribers', ['doi' => $doi, 'notifyOpen' => false]),
                $make('embedding.compute',  ['doi' => $doi]),
            ],
            'submit' => [
                $make('datacite.register',  ['doi' => $doi]),
                $make('mail.creation',      ['doi' => $doi, 'isNewVersion' => false, 'userId' => $actingUserId]),
                $make('notify.subscribers', ['doi' => $doi, 'notifyOpen' => false]),
                $make('embedding.compute',  ['doi' => $doi]),
            ],
            'version.major' => [
                $make('datacite.register',  ['doi' => $doi]),
                $make('datacite.update',    ['doi' => $doi, 'linkedDoi' => $linkedDoi, 'isMajorVersion' => true]),
                $make('mail.creation',      ['doi' => $doi, 'isNewVersion' => true, 'userId' => $actingUserId]),
                $make('notify.subscribers', ['doi' => $doi, 'notifyOpen' => false]),
                $make('embedding.compute',  ['doi' => $doi]),
            ],
            'version.minor' => [
                $make('datacite.update',    ['doi' => $doi, 'isMajorVersion' => false]),
                $make('mail.creation',      ['doi' => $doi,'isNewVersion' => true,'userId' => $actingUserId,'firstAuthorOnly' => $firstAuthorOnly,]),
                $make('embedding.compute',  ['doi' => $doi]),
                $make('notify.subscribers', ['doi' => $doi, 'notifyOpen' => false, 'skipMinor' => true]),
            ],
            default => 
                throw new InternalErrorException()
        };
    }

    /**
     * Convert an OutboxMessage entity into a specific message object for dispatching.
     * 
     * @param OutboxMessage $outbox The OutboxMessage entity to convert
     * @return object The corresponding message object for dispatch
     * @throws InternalErrorException if the outbox type is unknown
     */
    private function toMessage(OutboxMessage $outbox): object
    {
        $payload = $outbox->getPayload();
        $outboxId = $outbox->getId();

        return match ($outbox->getType()) {
            'datacite.register' => new RegisterDataciteMessage($payload['doi'], $outboxId),
            'datacite.update'    => new UpdateDataciteMessage($payload['doi'], $outboxId, $payload['linkedDoi'] ?? null, $payload['isMajorVersion'] ?? false),
            'mail.creation'      => new SendDatasetMailMessage($payload['doi'], $outboxId, (int) ($payload['userId'] ?? 0), (bool) ($payload['isNewVersion'] ?? false), (bool) ($payload['firstAuthorOnly'] ?? false)),
            'notify.subscribers' => new NotifySubscribersMessage($payload['doi'], $outboxId, $payload['notifyOpen'] ?? false, $payload['skipMinor'] ?? false),
            'embedding.compute'  => new UpdateEmbeddingMessage($payload['doi'], $outboxId),
            default => throw new InternalErrorException()
        };
    }

    /**
     * Dispatch an array of OutboxMessage entities to the message bus.
     * Marks each outbox event as dispatched or failed based on the outcome.
     * 
     * @param OutboxMessage[] $outboxEvents The array of OutboxMessage entities to dispatch
     */
    private function dispatchOutboxEvents(array $outboxEvents): void
    {
        foreach ($outboxEvents as $event) {
            try {
                $message = $this->toMessage($event);
                $this->bus->dispatch($message);
                $this->outboxStatus->markDispatched($event->getId());
            } catch (\Throwable $e) {
                $this->logger->error('Dispatch failed for outbox ' . $event->getId() . ': ' . $e->getMessage());
                $this->outboxStatus->markFailed($event->getId(), $e->getMessage());
            }
        }
    }

    /**
     * Persist a dataset entity as a draft with version v0 and a temporary DOI.
     *
     * @param Dataset $dataset The dataset entity to save as draft
     * @return int The database ID of the persisted draft
     */
    private function saveDraft(Dataset $dataset): int
    {
        if (!$this->em->isOpen()) {
            $this->logger->error('Cannot save draft because EntityManager is closed');
            throw new InternalErrorException();
        }

         // Set version to v0 since it's a draft.
        $dataset->setVersion("v0");
        $dataset->setReviewed(false); // Drafts are not reviewed
        $dataset->setMetadataVector($this->ensureMetadataVectorDimensions($dataset->getMetadataVector()));

        $this->em->persist($dataset);
        $this->em->flush();

        $doi = "DRAFT-" . $dataset->getId(); // Set a temporary DOI for drafts
        $dataset->setDoi($doi);

        // Flush again to save the DOI
        $this->em->flush();

        return $dataset->getId();
    }

    /**
     * Generate a default metadata vector of fixed dimensions with the first element set to 1.0 and the rest to 0.0.
     * 
     * @return array The default metadata vector
     */
    private function defaultMetadataVector(): array
    {
        $vector = array_fill(0, self::METADATA_VECTOR_DIMENSIONS, 0.0);
        $vector[0] = 1.0;
        return $vector;
    }

    /**
     * Ensure that the provided metadata vector has the correct dimensions and is normalized.
     * 
     * @param array|null $vector The metadata vector to validate and normalize
     * @return array The validated and normalized metadata vector
     */
    private function ensureMetadataVectorDimensions(?array $vector): array
    {
        if (!is_array($vector) || count($vector) !== self::METADATA_VECTOR_DIMENSIONS) {
            return $this->defaultMetadataVector();
        }

        $normalized = array_map(static fn($v) => is_numeric($v) ? (float) $v : 0.0, $vector);
        $magnitudeSquared = 0.0;
        foreach ($normalized as $value) {
            $magnitudeSquared += $value * $value;
        }

        if ($magnitudeSquared <= 0.0) {
            return $this->defaultMetadataVector();
        }

        return $normalized;
    }

    /**
     * Get the absolute upload directory path for a given dataset DOI.
     * 
     * @param string $doi The dataset DOI
     * @return string The absolute path to the upload directory
     */
    private function getUploadDirForDoi(string $doi): string
    {
        return $this->getStorageSubDirFromDoi($doi);
    }

    /**
     * Get the upload URL for a file based on its DOI and saved name.
     * 
     * @param string $doi The dataset DOI
     * @param string $savedName The name of the saved file
     * @return string The upload URL
     */
    private function getUploadUrlForFile(string $doi, string $savedName): string
    {
        return rtrim($this->getUploadDirForDoi($doi), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $savedName;
    }

    /**
     * Resolve the absolute file path for a document entry, checking both the 'url' and 'saved' fields.
     * 
     * @param array $docEntry The document entry containing 'url' and/or 'saved' fields
     * @param string $doi The dataset DOI for constructing the upload path
     * @return string|null The resolved absolute file path, or null if not found
     */
    private function resolveDocEntryPath(array $docEntry, string $doi): ?string
    {
        $uploadRoot = realpath(rtrim($_ENV['UPLOAD_DIR'], DIRECTORY_SEPARATOR));

        if (!empty($docEntry['url']) && is_string($docEntry['url']) && is_file($docEntry['url'])) {
            $realUrlPath = realpath($docEntry['url']);
            if ($uploadRoot !== false && $realUrlPath !== false
                && str_starts_with($realUrlPath . DIRECTORY_SEPARATOR, $uploadRoot . DIRECTORY_SEPARATOR)
                && is_readable($realUrlPath)) {
                return $docEntry['url'];
            }
        }

        if (empty($docEntry['saved'])) {
            return null;
        }

        $saved = $docEntry['saved'];
        if (str_contains($saved, '/') || str_contains($saved, '\\') || str_contains($saved, '..')) {
            $this->logger->error('Rejected doc entry with unsafe saved filename: ' . $saved);
            return null;
        }

        $candidate = $this->getUploadDirForDoi($doi) . DIRECTORY_SEPARATOR . $saved;
        $realCandidate = realpath($candidate);

        if ($uploadRoot === false || $realCandidate === false
            || !str_starts_with($realCandidate . DIRECTORY_SEPARATOR, $uploadRoot . DIRECTORY_SEPARATOR)
            || !is_readable($realCandidate)) {
            return null;
        }

        return $realCandidate;
    }

    /**
     * Check if an uploaded file matches an existing document entry by comparing original names, file sizes, and SHA-256 hashes.
     * 
     * @param UploadedFile $uploadedFile The uploaded file to compare
     * @param array $existingEntry The existing document entry with 'original' and 'saved' fields
     * @param string $existingDoi The DOI of the existing dataset for path resolution
     * @return bool True if the uploaded file matches the existing entry, false otherwise
     */
    private function uploadedFileMatchesExisting(UploadedFile $uploadedFile, array $existingEntry, string $existingDoi): bool
    {
        $existingOriginal = $existingEntry['original'] ?? null;
        $incomingOriginal = $uploadedFile->getClientOriginalName();
        if (!$existingOriginal || $existingOriginal !== $incomingOriginal) {
            return false;
        }

        $existingPath = $this->resolveDocEntryPath($existingEntry, $existingDoi);
        $incomingPath = $uploadedFile->getPathname();

        if (!$existingPath || !is_file($existingPath) || !is_file($incomingPath)) {
            return false;
        }

        $existingSize = @filesize($existingPath);
        $incomingSize = @filesize($incomingPath);
        if ($existingSize === false || $incomingSize === false || $existingSize !== $incomingSize) {
            return false;
        }

        return hash_file('sha256', $existingPath) === hash_file('sha256', $incomingPath);
    }

    /**
     * Recursively remove a directory and all its contents.
     * Refuses to act on anything outside the configured upload root, since the
     * directory path can be derived from data that ultimately traces back to
     * user input (e.g. a dataset DOI).
     *
     * @param string $dir The directory path to remove
     */
    private function removeDirectoryRecursively(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $uploadRoot = realpath(rtrim($_ENV['UPLOAD_DIR'], DIRECTORY_SEPARATOR));
        $realDir = realpath($dir);

        if ($uploadRoot === false || $realDir === false
            || !str_starts_with($realDir . DIRECTORY_SEPARATOR, $uploadRoot . DIRECTORY_SEPARATOR)) {
            $this->logger->error('Refused to remove directory outside upload root: ' . $dir);
            return;
        }

        $items = scandir($dir);
        if ($items === false) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path)) {
                $this->removeDirectoryRecursively($path);
            } else {
                @unlink($path);
            }
        }

        @rmdir($dir);
    }

    /**
     * Build and persist a new draft Dataset entity from input data.
     * Handles category assignment, file uploads, metadata extraction, and embedding generation.
     *
     * @param array $data Associative array of draft dataset fields, files, and metadata
     * @return Dataset The persisted draft dataset entity
     * @throws \RuntimeException On file upload or metadata processing failure
     */
    public function CreateDraft(array $data): Dataset
    {
        $dataset = new Dataset();
        $dataset->setCreatedAt(isset($data['createdAt']) ? new DateTimeImmutable($data['createdAt']) : new DateTimeImmutable());
        $dataset->setUpdatedAt(new DateTimeImmutable());
        $dataset->setReviewed(false); // Drafts are not reviewed
        $dataset->setVersion("v0"); // Required before first flush (DB column is NOT NULL)
        $dataset->setMetadataVector($this->defaultMetadataVector()); // Temporary value until metadata embedding is computed

        try{
            // Extract and set categories (scientificDomains)
            if (isset($data['scientificDomains']) && is_array($data['scientificDomains'])) {
                foreach ($data['scientificDomains'] as $categoryId) {
                    if (!empty($categoryId)) {
                        // Find or create category
                        $category = $this->categoryRepository->findOneBy(['id' => $categoryId]);
                        if (!$category) {
                            $this->logger->error('Category not found for ID: ' . $categoryId);
                            throw new CategoryNotFoundException();
                        }
                        $dataset->addCategory($category);
                    }
                }
            }

            // Create dataset metadata from $data array
            $createMetadataResult = $this->createMetadata($data);
            $metadata = $createMetadataResult[0];
            $metadata_vector = $createMetadataResult[2];
            $user = $createMetadataResult[1];
            $this->syncContributors($dataset, $metadata);

            if ($user) {
                foreach ($user as $u) {
                    // Add user to the many-to-many relationship
                    if ($u instanceof User) {
                        $dataset->addUser($u);
                    }
                }
            }

            // Add category names to metadata for Elasticsearch indexing
            if ($dataset->getCategories()->count() > 0) {
                $categoryIds = array_map(fn($cat) => $cat->getId(), $dataset->getCategories()->toArray());
                $metadata['category'] = $categoryIds;
            }

            $dataset->setMetadata($metadata);
            $dataset->setMetadataVector($this->ensureMetadataVectorDimensions($metadata_vector));
            
            // v0 already set before first flush

            // First flush only after metadata + metadata_vector are ready.
            $this->em->persist($dataset);
            $this->em->flush();

            // Set draft DOI after ID allocation.
            $dataset->setDoi("DRAFT-" . $dataset->getId());

            // Merge files from both 'datasetFiles' and 'doc' fields
            $allFiles = [];
            if (isset($data['datasetFiles']) && is_array($data['datasetFiles'])) {
                $allFiles = array_merge($allFiles, $data['datasetFiles']);
            }
            if (isset($data['doc']) && is_array($data['doc'])) {
                $allFiles = array_merge($allFiles, $data['doc']);
            }

            // Validate all uploaded files up front (extension+mime pairing, size) and the batch quota
            $incomingUploadCount = 0;
            foreach ($allFiles as $file) {
                if ($file instanceof \Symfony\Component\HttpFoundation\File\UploadedFile) {
                    $this->validateUploadedFile($file); // throws generic RuntimeException on failure
                    $incomingUploadCount++;
                }
            }
            $this->assertFileCountWithinQuota(0, $incomingUploadCount);

            // Re-validate every `importDoc` reference: the file must actually exist inside this
            // dataset's own upload directory before we attach it. A client cannot import an
            // arbitrary or nonexistent saved-file reference.
            if (isset($data['importDoc']) && is_array($data['importDoc'])) {
                foreach ($data['importDoc'] as $docEntry) {
                    if (isset($docEntry['original']) && isset($docEntry['saved'])) {
                        if ($this->importDocEntryExists($dataset->getDoi(), $docEntry['saved'])) {
                            $dataset->addDocFile($docEntry['original'], $docEntry['saved']);
                        } else {
                            $this->logger->error('Rejected importDoc entry that does not exist in dataset directory: ' . json_encode($docEntry));
                        }
                    }
                }
            }

            if (!empty($allFiles)) {
                $uploadDir = $this->getUploadDirForDoi($dataset->getDoi());
                $this->safeMkdir($uploadDir);
                foreach ($allFiles as $file) {
                    if ($file instanceof \Symfony\Component\HttpFoundation\File\UploadedFile) {
                        $originalName = $file->getClientOriginalName();
                        try {
                            $storedName = $this->securePersistUploadedFile($file, $uploadDir);
                            $dataset->addDocFile($originalName, $storedName);
                            $dataset->setUpdatedAt(new DateTimeImmutable());
                        } catch (\Exception $e) {
                            $this->logger->error('Failed to upload file "' . $originalName . '": ' . $e->getMessage());
                            throw new InternalErrorException();
                        }
                    }
                }
            }
        } catch (CategoryNotFoundException $e) {
            throw $e; // let domain exceptions pass through unchanged
        } catch (\Exception $e) {
            $this->logger->error('Error creating draft dataset: ' . $e->getMessage());
            throw new InternalErrorException();
        }

        try{
            $this->em->persist($dataset);
            $this->em->flush();

        }catch (\Exception $e) {
            $this->logger->error('Error saving draft dataset: ' . $e->getMessage());
            throw new InternalErrorException();
        }

        return $dataset;
    }

    /**
     * Convert metadata array values to text for embedding generation.
     * Only uses scalar values, recursively extracting from nested arrays.
     * 
     * @param array $metadata The metadata to convert
     * @return string Concatenated text representation of values
     */
    private function metadataToText(array $metadata): string
    {
        $parts = [];
        $usedKeys = ['title', 'subtitle', 'description', 'category', 'sampleType', 'keywords']; // Prioritize these keys for embedding

        
        foreach ($metadata as $key => $value) {
            if ($value === null || $value === '' || !(in_array($key, $usedKeys))) {
                continue;
            }
            
            if (is_array($value)) {
                foreach ($value as $item) {
                    if (is_array($item)) {
                        foreach ($item as $itemValue) {
                            if (is_scalar($itemValue) && $itemValue !== '') {
                                $parts[] = (string) $itemValue;
                            }
                        }
                    } elseif (is_scalar($item) && $item !== '') {
                        $parts[] = (string) $item;
                    }
                }
            } elseif (is_scalar($value)) {
                $parts[] = (string) $value;
            }
        }
        
        $text = implode(' ', array_filter(array_map('trim', $parts)));
        return $text ?: 'dataset';
    }

    /**
     * Regenerate and update dense vectors (embeddings) for all datasets in the database.
     * Iterates over every dataset, converts metadata to text, calls the embedding service,
     * and persists the updated vectors in batches of 10.
     *
     * @return array Summary with keys: total, updated, failed, skipped
     */
    public function updateDenseVector(): array
    {
        $datasets = $this->em->getRepository(Dataset::class)->findAll();
        $total = count($datasets);
        // $this->logger->info('Starting vector update for ' . $total . ' datasets');
        
        $updated = 0;
        $failed = 0;
        $skipped = 0;
        
        foreach ($datasets as $index => $dataset) {
            try {
                $metadata = $dataset->getMetadata();
                
                if (empty($metadata)) {
                    $this->logger->warning('Dataset #' . $dataset->getId() . ' has empty metadata, skipping');
                    $skipped++;
                    continue;
                }
                
                // Generate metadata dense vector using embedding API
                $textToEmbed = $this->metadataToText($metadata);
                
                if (empty($textToEmbed) || $textToEmbed === 'dataset') {
                    $this->logger->warning('Dataset #' . $dataset->getId() . ' has no meaningful text for embedding, skipping');
                    $skipped++;
                    continue;
                }
                
                try{
                    $response = $this->httpClient->request('POST', $_ENV['EMBEDDING_URL'], [
                        'headers' => ['Authorization' => 'Bearer ' . $this->embeddingTokenService->issue('search')],
                        'json' => ['text' => $textToEmbed],
                        'timeout' => 30,
                    ]);
                } catch (\Throwable $e) {
                    $this->logger->error('Failed to get embedding for dataset #' . $dataset->getId() . ': ' . $e->getMessage());
                    throw new InternalErrorException();
                }   
                
                $embeddingData = $response->toArray();
                if (!isset($embeddingData['embedding'])) {
                    $this->logger->error('Dataset #' . $dataset->getId() . ': Embedding service response missing embedding key');
                    $failed++;
                    continue;
                }
                
                $metadata_vector = $embeddingData['embedding'];
                $dataset->setMetadataVector($metadata_vector);
                $this->em->persist($dataset);
                $updated++;
                
                // Flush every 10 datasets for performance
                if (($index + 1) % 10 === 0) {
                    $this->em->flush();
                    $this->logger->info('Progress: ' . ($index + 1) . '/' . $total . ' datasets processed');
                }
                
            } catch (\Exception $e) {
                $this->logger->error('Failed to update dataset #' . $dataset->getId() . ': ' . $e->getMessage());
                $failed++;
                continue;
            } 
        }
        
        // Final flush for remaining datasets
        $this->em->flush();
        
        $result = [
            'total' => $total,
            'updated' => $updated,
            'failed' => $failed,
            'skipped' => $skipped,
        ];
        
        $this->logger->info('Vector update completed', $result);
        
        return $result;
    }

    /**
     * Update an existing draft dataset with new metadata, files, and categories.
     * Optionally publishes the draft by assigning version v1 and a real DOI.
     *
     * @param Dataset $dataset The existing draft dataset to update
     * @param array   $data    New data (metadata fields, files, categories)
     * @param bool    $submit  If true, publish the draft (assign DOI and v1)
     * @param int     $userId  The ID of the user performing the update
     * @return Dataset The updated (or published) dataset entity
     */
    public function updateDraft(Dataset $dataset, array $data, bool $submit, int $userId): Dataset
    {
        $createMetadataResult = $this->createMetadataWithoutEmbedding($data);
        $metadata = $createMetadataResult[0];
        $metadata_vector = $this->defaultMetadataVector(); // Embedding will be generated later
        $user = $createMetadataResult[1];
        $this->syncContributors($dataset, $metadata);
 
        $previousDoi = (string) $dataset->getDoi();
        $previousUploadDir = $this->getUploadDirForDoi($previousDoi);
 
        //Remove all previously linked users
        foreach ($dataset->getUsers()->toArray() as $u){
            $dataset->removeUser($u);
        }
 
        if ($user) {
            foreach($user as $u) {
                // Add user to the many-to-many relationship
                if ($u instanceof User) {
                    $dataset->addUser($u);
                }
            }
        }
 
        // Extract and set categories (scientificDomains)
        if (isset($data['scientificDomains']) && is_array($data['scientificDomains'])) {
            foreach ($data['scientificDomains'] as $categoryId) {
                if (!empty($categoryId)) {
                    // Find or create category
                    $category = $this->categoryRepository->findOneBy(['id' => $categoryId]);
                    if (!$category) {
                        $this->logger->error('Category not found for ID: ' . $categoryId);
                        throw new CategoryNotFoundException();
                    }
                    $dataset->addCategory($category);
                }
            }
        }
        // Add category names to metadata for Elasticsearch indexing
        if ($dataset->getCategories()->count() > 0) {
            $categoryIds = array_map(fn($cat) => $cat->getId(), $dataset->getCategories()->toArray());
            $metadata['category'] = $categoryIds;
        }
 
        $dataset->setMetadata($metadata);
        $dataset->setMetadataVector($metadata_vector);
        $dataset->setUpdatedAt(new DateTimeImmutable());
 
        if ($submit) {
            $dataset->setVersion("v1");
            $dataset->setDOI($this->generateDOI());
 
            // Make sure all old files are moved to the new DOI directory if the DOI has changed
            if ($previousDoi !== (string) $dataset->getDoi()) {
                $newUploadDir = $this->getUploadDirForDoi((string) $dataset->getDoi());
                $this->safeMkdir($newUploadDir);
                if (is_dir($previousUploadDir)) {
                    $files = scandir($previousUploadDir);
                    if ($files !== false) {
                        foreach ($files as $file) {
                            if ($file === '.' || $file === '..') {
                                continue;
                            }
                            rename($previousUploadDir . '/' . $file, $newUploadDir . '/' . $file);
                        }
                    }
                }
            }
            // Remove the old DOI directory if it's empty
            if (is_dir($previousUploadDir)) {
                $remainingFiles = scandir($previousUploadDir);
                if ($remainingFiles !== false && count($remainingFiles) <= 2) { // Only '.' and '..' remain
                    rmdir($previousUploadDir);
                }
            }
        }
 
        $targetDoi = (string) $dataset->getDoi();
        $targetUploadDir = $this->getUploadDirForDoi($targetDoi);
        $this->safeMkdir($targetUploadDir);
 
        $olddoc = $dataset->getDoc() ?? [];
 
        // Count incoming uploads to ensure they don't exceed the quota
        $incomingUploadCount = 0;
        foreach ((array) ($data['datasetFiles'] ?? []) as $file) {
            if ($file instanceof \Symfony\Component\HttpFoundation\File\UploadedFile) {
                $incomingUploadCount++;
            }
        }
        $this->assertFileCountWithinQuota(count($olddoc), $incomingUploadCount);
 
        // Finally, build the new doc list based on the incoming data and existing files
        $newDocList = $this->buildDocList($data, $olddoc, $previousDoi, $targetDoi, $targetUploadDir);
        if ($incomingUploadCount > 0) {
            $dataset->setUpdatedAt(new DateTimeImmutable());
        }
 
        if ($submit && $previousDoi !== $targetDoi) {
            foreach ($newDocList as &$docEntry) {
                if (!isset($docEntry['saved'])) {
                    continue;
                }
 
                $sourcePath = $this->resolveDocEntryPath($docEntry, $previousDoi);
                $targetPath = rtrim($targetUploadDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $docEntry['saved'];
 
                if ($sourcePath && is_file($sourcePath) && $sourcePath !== $targetPath) {
                    if (!is_dir(dirname($targetPath))) {
                        mkdir(dirname($targetPath), 0777, true);
                    }
                    if (!is_file($targetPath)) {
                        if (!@rename($sourcePath, $targetPath)) {
                            @copy($sourcePath, $targetPath);
                        }
                    }
                }
 
                $docEntry['url'] = $this->getUploadUrlForFile($targetDoi, $docEntry['saved']);
            }
            unset($docEntry);
 
            if (is_dir($previousUploadDir) && $previousUploadDir !== $targetUploadDir) {
                $this->removeDirectoryRecursively($previousUploadDir);
            }
        }
 
        // Set the computed doc list for the dataset
        $dataset->setDoc($newDocList);
 
        // If now open edit or add embargoDate
        if (isset($dataset->getMetadata()['accessType'])){
            if ($dataset->getMetadata()['accessType'] ==='Open'){
                $dataset->setMetadata(array_merge($dataset->getMetadata(), ['embargoDate' => (new DateTimeImmutable())->format('Y-m-d')]));
            }
            // if now closed remove embargoDate
            elseif ($dataset->getMetadata()['accessType'] ==='Closed'){
                $dataset->setMetadata(array_filter($dataset->getMetadata(), function($k) {
                    return $k !== 'embargoDate';
                }, ARRAY_FILTER_USE_KEY));
            }
        }
 
        $this->em->persist($dataset);
        $this->em->flush();
 
        if ($submit) {
            $outboxEvents = $this->buildOutboxEvents($dataset, 'submit', null, $userId);
            foreach ($outboxEvents as $event) {
                $this->em->persist($event);
            }
            $this->em->flush();
            $this->dispatchOutboxEvents($outboxEvents);
        }
 
        return $dataset;
    }

    /**
     * Create a new version of an existing dataset.
     * Determines if the change is major (new DOI) or minor (same DOI),
     * handles file merging, metadata update, and DataCite registration.
     *
     * @param Dataset $dataset The existing dataset to version from
     * @param array   $data    New version data (metadata fields, files, categories)
     * @param int     $id      The ID of the user performing the versioning
     * @return Dataset The new versioned dataset entity
     */
    public function addVersion(Dataset $dataset, array $data, int $id): Dataset
    {
        // Create a new dataset version based on the existing one
        $newDataset = clone $dataset;
        $newDataset->resetId(); // Reset ID for new entity
        $newDataset->setViewStat(NULL); // Reset view statistics for the new version
        $newDataset->setUpdatedAt(new DateTimeImmutable());
        $newDataset->setReviewed(false); // New version is not reviewed by default
        $newDataset->resetSyncState();
 
        //Remove all previously linked users
        foreach ($newDataset->getUsers()->toArray() as $u){
            $newDataset->removeUser($u);
        }
 
        // Update the new dataset with the provided data
        $createMetadataResult = $this->createMetadataWithoutEmbedding($data);
        $metadata = $createMetadataResult[0];
        $user = $createMetadataResult[1];
        $this->syncContributors($newDataset, $metadata);
        if ($user) {
            foreach ($user as $u) {
                if ($u instanceof User) {
                    $newDataset->addUser($u);
                }
            }
        }
 
        $metadata_vector = $this->defaultMetadataVector(); // Embedding will be generated later
 
        $previousDoi = (string) $dataset->getDoi();
        $olddoc = $dataset->getDoc() ?? [];
        $oldByOriginal = [];
        foreach ($olddoc as $d) {
            if (isset($d['original'])) {
                $oldByOriginal[$d['original']] = $d;
            }
        }
 
        // Determine which files are being kept, which are new uploads, and whether any files have changed
        $requestedOriginals = [];
        $incomingUploadCount = 0;
        $filesChanged = false;
 
        foreach ((array) ($data['datasetFiles'] ?? []) as $file) {
            if (!$file instanceof \Symfony\Component\HttpFoundation\File\UploadedFile) {
                continue;
            }
            $incomingUploadCount++;
            $name = $file->getClientOriginalName();
            $requestedOriginals[] = $name;
            // même nom mais contenu différent => les fichiers ont changé
            if (isset($oldByOriginal[$name])
                && !$this->uploadedFileMatchesExisting($file, $oldByOriginal[$name], $previousDoi)) {
                $filesChanged = true;
            }
        }
 
        $kept = $data['datasetFileOldList'] ?? [];
        if (is_string($kept)) {
            $kept = json_decode($kept, true);
        }
        foreach ((is_array($kept) ? $kept : []) as $entry) {
            $orig = is_array($entry) ? ($entry['original'] ?? null) : (is_string($entry) ? $entry : null);
            if (is_string($orig) && $orig !== '') {
                $requestedOriginals[] = $orig;
            }
        }
 
        $requestedOriginals = array_unique($requestedOriginals);
        $filesChanged = $filesChanged
            || array_diff($requestedOriginals, array_keys($oldByOriginal)) !== []
            || array_diff(array_keys($oldByOriginal), $requestedOriginals) !== [];
 
        // Now compute majorVersion using inputs, not the not-yet-updated $newDataset
        $majorVersion = $this->versionType($dataset->getMetadata(), $metadata, $filesChanged);
        if ($majorVersion) {
            $newDataset->setDoi($this->generateDOI());
        } else {
            $newDataset->setDoi($dataset->getDoi());
        }
        // Resolve source/target DOIs and upload directories now that the new DOI is settled
        $targetDoi = (string) $newDataset->getDoi();
        $targetUploadDir = $this->getUploadDirForDoi($targetDoi);
        $this->safeMkdir($targetUploadDir);
 
        $this->assertFileCountWithinQuota(count($olddoc), $incomingUploadCount);
 
        // Final doc list (validated uploads + doc kept by name)
        $newDocList = $this->buildDocList($data, $olddoc, $previousDoi, $targetDoi, $targetUploadDir);
        if ($incomingUploadCount > 0) {
            $newDataset->setUpdatedAt(new DateTimeImmutable());
        }
 
        // If this is a major version (new DOI/new directory), physically copy any kept old
        // files across so the new dataset's directory is self-contained. The old dataset
        // is preserved in the versioning table, so we copy rather than move/delete the source.
        if ($targetDoi !== $previousDoi) {
            foreach ($newDocList as &$docEntry) {
                if (!isset($docEntry['saved'])) {
                    continue;
                }
 
                $sourcePath = $this->resolveDocEntryPath($docEntry, $previousDoi);
                $targetPath = rtrim($targetUploadDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $docEntry['saved'];
 
                if ($sourcePath && is_file($sourcePath) && $sourcePath !== $targetPath && !is_file($targetPath)) {
                    @copy($sourcePath, $targetPath);
                }
 
                $docEntry['url'] = $this->getUploadUrlForFile($targetDoi, $docEntry['saved']);
            }
            unset($docEntry);
        }
 
        // Set the computed doc list for the new dataset
        $newDataset->setDoc($newDocList);
 
        // Extract and set categories (scientificDomains): sync the clone with the submitted list
        if (isset($data['scientificDomains']) && is_array($data['scientificDomains'])) {
            $wanted = [];
            foreach ($data['scientificDomains'] as $categoryId) {
                if (empty($categoryId)) {
                    continue;
                }
                $category = $this->categoryRepository->findOneBy(['id' => $categoryId]);
                if (!$category) {
                    $this->logger->error('Category not found for ID: ' . $categoryId);
                    throw new CategoryNotFoundException();
                }
                $wanted[$category->getId()] = $category;
            }

            // Remove categories that were dropped
            foreach ($newDataset->getCategories()->toArray() as $existing) {
                if (!isset($wanted[$existing->getId()])) {
                    $newDataset->removeCategory($existing);
                }
            }

            // Add the new ones (addCategory ignores duplicates)
            foreach ($wanted as $category) {
                $newDataset->addCategory($category);
            }
        }
        
        // Add category names to metadata for Elasticsearch indexing
        if ($newDataset->getCategories()->count() > 0) {
            $categoryIds = array_map(fn($cat) => $cat->getId(), $newDataset->getCategories()->toArray());
            $metadata['category'] = $categoryIds;
        }
 
        // Set metadata on dataset AFTER categories are added
        $newDataset->setMetadata($metadata);
        $newDataset->setMetadataVector($metadata_vector);
 
        if ($newDataset->getMetadata()['accessType'] !== $dataset->getMetadata()['accessType']){
            // If now open edit or add embargoDate
            if ($newDataset->getMetadata()['accessType'] ==='Open'){
                $newDataset->setMetadata(array_merge($newDataset->getMetadata(), ['embargoDate' => (new DateTimeImmutable())->format('Y-m-d')]));
            }
            // if now closed remove embargoDate
            elseif ($newDataset->getMetadata()['accessType'] ==='Closed'){
                $newDataset->setMetadata(array_filter($newDataset->getMetadata(), function($k) {
                    return $k !== 'embargoDate';
                }, ARRAY_FILTER_USE_KEY));
            }
        }
 
        if ($majorVersion) {
 
            $newDataset->setVersion($this->nextVersion((string) $dataset->getVersion(), true));
 
            // Move old dataset to versioning table and persist the new dataset
            $this->datasetRepository->saveNewVersion($dataset, $newDataset);
 
            $outboxEvents = $this->buildOutboxEvents($newDataset, 'version.major', (string) $dataset->getDoi(), $id);
            foreach ($outboxEvents as $event) {
                $this->em->persist($event);
            }
            $this->em->flush();
            $this->dispatchOutboxEvents($outboxEvents);
 
        } else {
            $newDataset->setVersion($this->nextVersion((string) $dataset->getVersion(), false));

            // Still change the new dataset in database
            try{
                $this->datasetRepository->saveNewVersion($dataset, $newDataset);
            }catch (\Throwable $e){
               $this->logger->error('Failed to save new version: ' . $e->getMessage());
               throw new InternalErrorException();
            }
            $outboxEvents = $this->buildOutboxEvents($newDataset, 'version.minor', null, $id);
            foreach ($outboxEvents as $event) {
                $this->em->persist($event);
            }
            $this->em->flush();
            $this->dispatchOutboxEvents($outboxEvents);
 
            // access-type-changed-to-Open subscriber notify is a distinct condition
            if ($dataset->getMetadata()['accessType'] !== $newDataset->getMetadata()['accessType']
                && $newDataset->getMetadata()['accessType'] === 'Open') {
                $extra = [$this->buildSingleOutboxEvent($newDataset, 'notify.subscribers', ['notifyOpen' => true])];
                $this->em->persist($extra[0]);
                $this->em->flush();
                $this->dispatchOutboxEvents($extra);
            }
        }
 
        return $newDataset;
    }

    /**
     * Create a real minor version of $dataset with new metadata (e.g. new citationDoi entries).
     * Same lifecycle as addVersion(), but only the first author is emailed.
     */
    public function addCitationVersion(Dataset $dataset, array $metadata): Dataset
    {
        $newDataset = clone $dataset;
        $newDataset->resetId();
        $newDataset->setViewStat(NULL);
        $newDataset->setUpdatedAt(new DateTimeImmutable());
        $newDataset->setMetadata(array_merge($newDataset->getMetadata(), ['embargoDate' => (new DateTimeImmutable())->format('Y-m-d')]));
        $newDataset->resetSyncState();
        // $newDataset->setReviewed(false); // uncomment if a new citation should un-review the dataset

        // Same DOI, same files, same authors (the clone already copies the users collection)
        $newDataset->setDoi($dataset->getDoi());
        $newDataset->setDoc($dataset->getDoc() ?? []);
        $newDataset->setMetadata($metadata);

        $newDataset->setVersion($this->nextVersion((string) $dataset->getVersion(), false));

        try {
            $this->datasetRepository->saveNewVersion($dataset, $newDataset);
        } catch (\Throwable $e) {
            $this->logger->error('Failed to save new citation version: ' . $e->getMessage());
            throw new InternalErrorException();
        }

        $outboxEvents = $this->buildOutboxEvents($newDataset, 'version.minor', null, null, true);
        foreach ($outboxEvents as $event) {
            $this->em->persist($event);
        }
        $this->em->flush();
        $this->dispatchOutboxEvents($outboxEvents);

        return $newDataset;
    }

    /**
     * Next version string. Major: v1.4 -> v2. Minor: v1.9 -> v1.10 (never rolls into the next major).
     */
    private function nextVersion(string $current, bool $major): string
    {
        if (!preg_match('/^v?(\d+)(?:\.(\d+))?$/i', trim($current), $m)) {
            throw new \InvalidArgumentException('Unrecognised version format: ' . $current);
        }

        $maj = (int) $m[1];
        $min = (int) ($m[2] ?? 0);

        return $major ? 'v' . ($maj + 1) : 'v' . $maj . '.' . ($min + 1);
    }

    /**
     * Build a new document list for a dataset version, merging old documents with new uploads and references.
     * Ensures that existing files are preserved if they match the new uploads or are explicitly kept
     */
    private function buildDocList(array $data, array $oldDoc, string $previousDoi, string $targetDoi, string $targetUploadDir): array
    {
        $oldByOriginal = [];
        foreach ($oldDoc as $d) {
            if (isset($d['original'])) {
                $oldByOriginal[$d['original']] = $d;
            }
        }

        $newDocList = [];
        $seen = [];

        $keepExisting = function (string $orig) use (&$newDocList, &$seen, $oldByOriginal, $targetDoi): void {
            if (!isset($oldByOriginal[$orig]) || isset($seen[$orig])) {
                return;
            }
            $entry = $oldByOriginal[$orig];
            $entry['url'] = $this->getUploadUrlForFile($targetDoi, $entry['saved']);
            $newDocList[] = $entry;
            $seen[$orig] = true;
        };

        // 1) Uploads réels
        foreach ((array) ($data['datasetFiles'] ?? []) as $file) {
            if (!$file instanceof \Symfony\Component\HttpFoundation\File\UploadedFile) {
                continue; // rien d'autre n'est accepté
            }
            $originalName = $file->getClientOriginalName();

            // Même fichier que l'existant : on le conserve tel quel
            if (isset($oldByOriginal[$originalName]) && !isset($seen[$originalName])
                && $this->uploadedFileMatchesExisting($file, $oldByOriginal[$originalName], $previousDoi)) {
                $keepExisting($originalName);
                continue;
            }

            try {
                $this->validateUploadedFile($file);
                $storedName = $this->securePersistUploadedFile($file, $targetUploadDir);
            } catch (\Exception $e) {
                $this->logger->error('Failed to upload file "' . $originalName . '": ' . $e->getMessage());
                throw new InternalErrorException();
            }

            // Un upload avec le même nom remplace l'entrée précédente
            $newDocList = array_values(array_filter($newDocList, fn($e) => ($e['original'] ?? null) !== $originalName));
            $newDocList[] = [
                'original' => $originalName,
                'saved'    => $storedName,
                'url'      => $this->getUploadUrlForFile($targetDoi, $storedName),
            ];
            $seen[$originalName] = true;
        }

        // 2) Fichiers conservés, par nom logique uniquement
        $kept = $data['datasetFileOldList'] ?? [];
        if (is_string($kept)) {
            $kept = json_decode($kept, true);
        }
        foreach ((is_array($kept) ? $kept : []) as $entry) {
            $orig = is_array($entry) ? ($entry['original'] ?? null) : (is_string($entry) ? $entry : null);
            if (is_string($orig) && $orig !== '') {
                $keepExisting($orig);
            }
        }

        return $newDocList;
    }

    /**
     * Build and return a single OutboxMessage of the given type for a dataset.
     * Used for one-off events that don't belong to a full create/submit/version bundle
     * (e.g. a conditional extra notification).
     *
     * @param Dataset $dataset The dataset the event is about
     * @param string  $type    Outbox message type (e.g. 'notify.subscribers')
     * @param array   $extraPayload Additional payload fields merged with ['doi' => ...]
     * @return OutboxMessage
     */
    private function buildSingleOutboxEvent(Dataset $dataset, string $type, array $extraPayload = []): OutboxMessage
    {
        $outboxMessage = new OutboxMessage();
        $outboxMessage->setAggregateType('dataset');
        $outboxMessage->setAggregateId($dataset->getDoi());
        $outboxMessage->setType($type);
        $outboxMessage->setPayload(array_merge(['doi' => $dataset->getDoi()], $extraPayload));
        $outboxMessage->setCreatedAt(new DateTimeImmutable());

        return $outboxMessage;
    }

    /**
     * Update DataCite metadata for a dataset that received a minor version update (same DOI).
     *
     * @param Dataset $newDataset The updated dataset with new metadata
     * @throws \RuntimeException If DataCite API returns an error
     */
    public function updateDataciteVersion(Dataset $newDataset): void
    {
        $doi = $newDataset->getDoi();

        $authConfig = DataCiteAuth::getAuthConfig();
        $doiEndpoint = $_ENV['DATACITE_URL'] . 'dois/' . $doi;

        $current = $this->httpClient->request('GET', $doiEndpoint, ['auth_basic' => $authConfig, 'timeout' => 30]);
        if ($current->getStatusCode() !== 200) {
            throw new \RuntimeException('Cannot read DOI from DataCite (' . $current->getStatusCode() . ').');
        }
        $existingXml = $current->getStatusCode() === 200
            ? base64_decode((string) ($current->toArray(false)['data']['attributes']['xml'] ?? ''), true)
            : false;

        // get isnewerversionof and ispreviousversionof from existing XML if present
        $keepTypes = ['IsPreviousVersionOf', 'IsNewVersionOf'];

        $versionRelatedIdentifiers = [];
        if ($existingXml !== false) {
            try {
                $existingXmlObj = new \SimpleXMLElement($existingXml);
                $existingXmlObj->registerXPathNamespace('d', 'http://datacite.org/schema/kernel-4');

                foreach ($existingXmlObj->xpath('//d:relatedIdentifier') ?: [] as $relatedIdentifier) {
                    $relationType = (string) $relatedIdentifier['relationType'];
                    if (!in_array($relationType, $keepTypes, true)) {
                        continue;
                    }
                    $versionRelatedIdentifiers[] = [
                        'relationType'          => $relationType,
                        'relatedIdentifier'     => trim((string) $relatedIdentifier),
                        'relatedIdentifierType' => (string) $relatedIdentifier['relatedIdentifierType'],
                    ];
                }
            } catch (\Exception $e) {
                $this->logger->warning('Failed to parse existing DataCite XML for DOI ' . $doi . ': ' . $e->getMessage());
            }
        }

        if ($versionRelatedIdentifiers !== []) {
            $newDataset->setMetadata(array_merge(
                $newDataset->getMetadata(),
                ['versionRelatedIdentifiers' => $versionRelatedIdentifiers]
            ));
        }

        $xml = $this->generateXML($newDataset)->asXML();
        try{
                $doiResponse = $this->httpClient->request('PUT', $doiEndpoint, [
                    'json' => [
                        'data' => [
                            'type' => 'dois',
                            'attributes' => [
                                'xml' => base64_encode($xml), // Encode XML as base64 to safely include in JSON
                            ],
                        ],
                    ],
                    'auth_basic' => $authConfig,
                    'timeout' => 30,
                ]);

        } catch (\Throwable $e) {
            $this->logger->error('Failed to register DOI with DataCite: ' . $e->getMessage());
            throw new InternalErrorException();
        }

        // Check the response
        if ($doiResponse->getStatusCode() !== 200) {
            $this->logger->error('Failed to register DOI with DataCite. Response: ' . $doiResponse->getContent(false));
            throw new InternalErrorException();
        }

    }

    /**
     * Determine whether a version change is major or minor.
     * Major if files differ or if key metadata fields (measurements, samplingPoints) changed.
     *
     * @param array $oldMetadata The previous dataset version
     * @param array $newMetadata The new dataset version
     * @param bool $filesChanged Whether the files have changed
     * @return bool True for major version, false for minor
     */
    private function versionType(array $oldMetadata, array $newMetadata, bool $filesChanged): bool
    {
        if ($filesChanged) {
            return true;
        }

        $majorKeys = ['measurements', 'samplingPoints'];
        foreach ($majorKeys as $key) {
            if (($oldMetadata[$key] ?? null) !== ($newMetadata[$key] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Update DataCite metadata for both old and new dataset versions to link them.
     * Adds IsNewVersionOf / IsPreviousVersionOf related identifiers.
     *
     * @param Dataset|DatasetVersioning $oldDataset The previous dataset version
     * @param Dataset $newDataset The new dataset version
     */
    public function modifyDataciteVersion(Dataset|DatasetVersioning $oldDataset, Dataset $newDataset): void
    {
        $oldDoi = $oldDataset->getDoi();
        $newDoi = $newDataset->getDoi();

        // A version whose registration never succeeded would make the links below fail
        $this->ensureRegistered($oldDataset);
        $this->ensureRegistered($newDataset);

        $this->addRelatedIdentifierToDatacite($newDoi, $oldDoi, 'IsNewVersionOf');
        $this->addRelatedIdentifierToDatacite($oldDoi, $newDoi, 'IsPreviousVersionOf');
    }

    private function ensureRegistered(Dataset|DatasetVersioning $dataset): void
    {
        $doi = $dataset->getDoi();
        if (!$this->registrar->isFindable($doi)) {
            $this->registrar->publish($doi, $this->generateXML($dataset)->asXML());
        }
    }

    /**
     * Add a related identifier to a DataCite DOI's metadata.
     * Ensures idempotency by checking for existing entries before adding.
     *
     * @param string $doi The DOI to update
     * @param string $relatedDoi The related DOI to add
     * @param string $relationType The type of relation (e.g., IsNewVersionOf)
     * @throws \RuntimeException If DataCite API returns an error
     */
    private function addRelatedIdentifierToDatacite(string $doi, string $relatedDoi, string $relationType): void
    {
        $endpoint = $_ENV['DATACITE_URL'] . 'dois/' . $doi;
        $auth = DataCiteAuth::getAuthConfig();

        $current = $this->httpClient->request('GET', $endpoint, ['auth_basic' => $auth, 'timeout' => 30]);
        if ($current->getStatusCode() !== 200) {
            throw new \RuntimeException('Cannot read DOI ' . $doi . ' from DataCite (' . $current->getStatusCode() . ').');
        }
        $xml = base64_decode((string) ($current->toArray(false)['data']['attributes']['xml'] ?? ''), true);
        if ($xml === false || $xml === '') {
            throw new \RuntimeException('No XML found on DataCite for ' . $doi);
        }

        $dom = new \DOMDocument();
        $dom->preserveWhiteSpace = false;
        $dom->loadXML($xml);
        $ns = $dom->documentElement->namespaceURI;
        $xp = new \DOMXPath($dom);
        $xp->registerNamespace('d', $ns);

        // Idempotent: Messenger retries must not add duplicates
        foreach ($xp->query('//d:relatedIdentifier') as $node) {
            if (strcasecmp(trim($node->textContent), $relatedDoi) === 0
                && $node->getAttribute('relationType') === $relationType) {
                return;
            }
        }

        $container = $xp->query('/d:resource/d:relatedIdentifiers')->item(0);
        if ($container === null) {
            $container = $dom->createElementNS($ns, 'relatedIdentifiers');
            // Schema order: relatedIdentifiers comes before these elements
            $before = $xp->query('/d:resource/d:sizes | /d:resource/d:formats | /d:resource/d:version | /d:resource/d:rightsList | /d:resource/d:descriptions | /d:resource/d:geoLocations | /d:resource/d:fundingReferences | /d:resource/d:relatedItems')->item(0);
            $before !== null
                ? $dom->documentElement->insertBefore($container, $before)
                : $dom->documentElement->appendChild($container);
        }

        $el = $dom->createElementNS($ns, 'relatedIdentifier');
        $el->appendChild($dom->createTextNode($relatedDoi));
        $el->setAttribute('relatedIdentifierType', 'DOI');
        $el->setAttribute('relationType', $relationType);
        $el->setAttribute('resourceTypeGeneral', 'Dataset');
        $container->appendChild($el);

        $response = $this->httpClient->request('PUT', $endpoint, [
            'json' => ['data' => ['type' => 'dois', 'attributes' => ['xml' => base64_encode($dom->saveXML())]]],
            'auth_basic' => $auth,
            'timeout' => 30,
        ]);
        if ($response->getStatusCode() !== 200) {
            throw new \RuntimeException('DataCite responded ' . $response->getStatusCode() . ' for ' . $doi . ': ' . $response->getContent(false));
        }
    }

    /**
     * Build a JSON metadata payload for DataCite API related identifiers.
     * Includes citation DOI and IGSN if present in dataset metadata.
     *
     * @param Dataset|DatasetVersioning $dataset The dataset to extract identifiers from
     * @return array DataCite-compatible JSON structure
     */
    private function getJsonMetadata(Dataset|DatasetVersioning $dataset): array
    {
        $metadata = $dataset->getMetadata();
        $json=["data"=>["type"=>"dois","attributes"=>["relatedIdentifiers"=>[]]]];

        $citationDois = $metadata["citationDoi"] ?? [];
        if (!is_array($citationDois)) {
            $citationDois = [$citationDois];
        }
        foreach ($citationDois as $citationDoi) {
            if (empty($citationDoi)) {
                continue;
            }

            // Handle new object format { doi, author, title }
            if (is_array($citationDoi) && isset($citationDoi['doi'])) {
                $doi = $citationDoi['doi'];
            } else {
                // Legacy string format
                $doi = $citationDoi;
            }

            if (empty($doi)) {
                continue;
            }

            $json["data"]["attributes"]["relatedIdentifiers"][]=[
                "relatedIdentifier"=> $doi,
                "relatedIdentifierType"=> "DOI",
                "relationType"=> "IsCitedBy"
            ];
        }
        if (isset($metadata["igsn"]) && !empty($metadata["igsn"])){
            $json["data"]["attributes"]["relatedIdentifiers"][]=[
                "relatedIdentifier"=> $metadata["igsn"],
                "relatedIdentifierType"=> "IGSN",
                "relationType"=> "IsIdenticalTo"
            ];
        }
        // $this->logger->info("Generated JSON metadata for DataCite: " . json_encode($json));
        return $json;
    }

    /**
     * Extract and normalize metadata, associated user, and embedding vector from raw data.
     * Maps form fields to metadata keys, resolves author emails to User entities,
     * and calls the embedding service to generate a dense vector.
     *
     * @param array $data Raw input data from the request
     * @return array [metadata array, User, metadata_vector array]
     * @throws \RuntimeException If embedding generation fails
     */
    private function createMetadata(array $data): array
    {
        // Update dataset metadata from $data array
        $metadata = [];
        $user = [];

        foreach ($data as $key => $value) {
            // Skip fields that are handled separately
            if ($key === "scientificDomains" || $key == 'importDoc' || $key === "datasetFile" || $key === "datasetFiles" || $key === "datasetFileOld" || $key === "datasetFileOldList" || $key === "keywordUris" || $key ==="id") {
                continue;
            }
            // Handle authors
            if ($key === "authors" && is_array($value)) {
                $metadata['auteur'] = array_map(
                    fn ($author) => is_array($author) ? $this->normalizePersonNames($author) : $author,
                    $value
                );
                foreach ($value as $authorIndex => $author) {
                    if (is_array($author) && isset($author['email'])) {
                        if (!str_contains($author['email'], '*')){
                            $user_ent = $this->em->getRepository(User::class)->findOneBy(['email' => $author['email']]);
                            if ($user_ent) {
                                $user[] = $user_ent;
                                $metadata['auteur'][$authorIndex]['email'] = $user_ent->getEmail();
                            }
                        }
                        else {
                            if ($author['orcid'] !== ''){
                                $user_ent = $this->em->getRepository(User::class)->findOneBy(['orcid_sub' => $author['orcid']]);
                            }
                            else {
                                $user_ent = $this->em->getRepository(User::class)->findOneBy(
                                    ['name' => $author['lastname'], 
                                    'firstname' => $author['firstname']]);
                            }
                            if (!is_array($user_ent) && $user_ent) {
                                $user[] = $user_ent;
                                $metadata['auteur'][$authorIndex]['email'] = $user_ent->getEmail();
                            }
                            elseif(is_array($user_ent)){
                                // if array keep only user with right institution
                                $filtered = array_filter($user_ent, function($u) use ($author) {
                                    return $u->getInstitution() === $author['institution'];
                                });
                                if (count($filtered) === 1) {
                                    $selectedUser = reset($filtered);
                                    $user[] = $selectedUser;
                                    $metadata['auteur'][$authorIndex]['email'] = $selectedUser->getEmail();
                                } else {
                                    throw new RuntimeException("Multiple users found", 404);
                                }
                            }
                            else{
                                throw new RuntimeException("author not find as user", 404);
                            }
                        }
                    }
                }
            } elseif ($key === "contributors" && is_array($value)) {
                $metadata['contributors'] = array_map(
                    fn ($contributor) => is_array($contributor) ? $this->normalizePersonNames($contributor) : $contributor,
                    $value
                );
                
            } elseif ($key === "fundings"){
                $metadata['fundings'] = $value;
            } elseif ($key === "earthPortalKeywords") {
                $metadata[$key] = $value;
            } elseif( $key === "keywords"){
                $metadata['keywords'] = $this->parseNamedStrings($value);
            } elseif (is_array($value)) {
                // Handle arrays and objects
                $metadata[$key] = $value;
            } elseif ($value !== null && $value !== "") {
                // Handle scalar values (strings, booleans, etc.)
                $metadata[$key] = $value;
            } 
        }
        $this->normalizeEarthPortalKeywords($metadata);
        // If embargo date is not explicitly set and access type is Open, set embargo date to now for datacite available date
        if(in_array('embargoDate', array_keys($metadata))){
            if($metadata['accessType'] === 'Open'){
                $metadata['embargoDate'] = (new DateTimeImmutable())->format('Y-m-d');
            }
        }

        // Generate metadata dense vector using embedding API
        $metadata_vector = [];
        if (!empty($metadata)) {
            try {
                $textToEmbed = $this->metadataToText($metadata);
                try{
                    $response = $this->httpClient->request('POST', $_ENV['EMBEDDING_URL'], [
                        'headers' => ['Authorization' => 'Bearer ' . $this->embeddingTokenService->issue('search')],
                        'json' => ['text' => $textToEmbed],
                        'timeout' => 60,
                    ]);
                } catch (\Throwable $e) {
                    $this->logger->error('Failed to get embedding from service: ' . $e->getMessage());
                    throw new InternalErrorException();
                }

                $embeddingData = $response->toArray();
                if (isset($embeddingData['embedding'])) {
                    $metadata_vector = $embeddingData['embedding'];
                } else {
                    $this->logger->error('Embedding service response missing embedding key.');
                    throw new InternalErrorException();
                }
            } catch (\Exception $e) {
                $this->logger->error('Failed to generate embedding: ' . $e->getMessage());
                throw new InternalErrorException();
            }
        }

        return  [$metadata, $user, $this->ensureMetadataVectorDimensions($metadata_vector)];
    }

    /**
     * Generate the next sequential DOI using the configured prefix and suffix.
     *
     * @return string The full DOI string (e.g. "10.12345/ORDAR-42")
     */
    private function generateDOI(): string
    {
        $doiPrefix = $_ENV['DATACITE_PREFIX']; // Example prefix, should be configured

        $alphabet = $_ENV['DOI_ALPHABET'];
        $doiSuffix = '';
        for ($i = 0; $i < 8; $i++) {
            $doiSuffix .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            if ($i === 3) { // Add a dash in the middle for readability
                $doiSuffix .= '-';
            }
        }

        return $doiPrefix . "/" . $doiSuffix;
    }

    /**
     * Register a newly published dataset DOI with the DataCite API.
     * Sends the DOI, landing page URL, and XML metadata.
     *
     * @param Dataset $dataset The dataset to register
     * @throws \RuntimeException If DataCite API credentials are missing or the request fails
     */
    public function sendDatacite(Dataset $dataset): void
    {
        $authConfig = DataCiteAuth::getAuthConfig();
        $doi = $dataset->getDoi();
        $xml = $this->generateXML($dataset)->asXML();

        if (empty($_ENV['DATACITE_URL'])) {
            $this->logger->error('DataCite API credentials are not properly configured.');
            throw new InternalErrorException();
        }

        try {
            $doiEndpoint = $_ENV['DATACITE_URL'] . 'dois';
            $landingPageUrl = $_ENV['FRONTEND_LINK'] . '/data/show/' . $dataset->getDOI(); // URL-encode the DOI for the landing page URL

            // Validate DOI and URL
            if (empty($doi) || empty($landingPageUrl)) {
                $this->logger->error('DOI or landing page URL is missing for dataset: ' . $dataset->getId());
                throw new InternalErrorException();
            }

            // Send the request
            try{
                $doiResponse = $this->httpClient->request('POST', $doiEndpoint, [
                    'json' => [
                        'data' => [
                            'type' => 'dois',
                            'attributes' => [
                                'doi' => $doi,
                                'event' => 'publish',
                                'url' => $landingPageUrl,
                                'xml' => base64_encode($xml), // Encode XML as base64 to safely include in JSON
                            ],
                        ],
                    ],
                    'auth_basic' => $authConfig,
                    'timeout' => 30,
                ]);

            } catch (\Throwable $e) {
                $this->logger->error('Failed to register DOI with DataCite: ' . $e->getMessage());
                throw new InternalErrorException();
            }
    
            // Check the response
            if ($doiResponse->getStatusCode() !== 201) {
                $this->logger->error('Failed to register DOI with DataCite. Response: ' . $doiResponse->getContent(false));
                throw new InternalErrorException();
            }

        } catch (\Exception $e) {
            $this->logger->error('Error communicating with DataCite API: ' . $e->getMessage());
            throw new InternalErrorException();
        }
    }

    /**
     * Minor update of an already registered DOI on DataCite (same DOI, no versioning links): metadata (XML, tolerant to missing fields)
     * and the landing page URL used for redirection.
     *
     * @throws \RuntimeException If the DataCite request fails
     */
    /**
     * @return array the JSON payload sent (or that would be sent when $dryRun is true, in which case nothing is written to DataCite)
     */
    public function refreshDatacite(Dataset $dataset, bool $dryRun = false, bool $mergeExisting = false): array
    {
        $doi = $dataset->getDoi();
        if (empty($doi) || empty($_ENV['DATACITE_URL']) || empty($_ENV['FRONTEND_LINK'])) {
            throw new \RuntimeException('Missing DOI, DATACITE_URL or FRONTEND_LINK.');
        }

        $endpoint = $_ENV['DATACITE_URL'] . 'dois/' . $doi;
        $authConfig = DataCiteAuth::getAuthConfig();

        $current = $this->httpClient->request('GET', $endpoint, ['auth_basic' => $authConfig, 'timeout' => 30]);
        if ($current->getStatusCode() !== 200 && !$dryRun) {
            throw new \RuntimeException('Cannot read DOI from DataCite (' . $current->getStatusCode() . ').');
        }
        $existingXml = $current->getStatusCode() === 200
            ? base64_decode((string) ($current->toArray(false)['data']['attributes']['xml'] ?? ''), true)
            : false;

        $xml = $this->generateXML($dataset, true, $this->resolveEarthPortalKeywords($dataset));
        if ($existingXml !== false && $existingXml !== '' && $mergeExisting === true) {
            $this->mergeExistingDataciteXml($xml, $existingXml);
        }

        $payload = [
            'data' => [
                'type' => 'dois',
                'attributes' => [
                    'url' => $_ENV['FRONTEND_LINK'] . '/data/show/' . $doi,
                    'xml' => base64_encode($xml->asXML()),
                ],
            ],
        ];
        if ($dryRun) {
            return $payload;
        }

        $response = $this->httpClient->request('PUT', $endpoint, [
            'json' => $payload,
            'auth_basic' => $authConfig,
            'timeout' => 30,
        ]);

        if ($response->getStatusCode() !== 200) {
            throw new \RuntimeException('DataCite responded ' . $response->getStatusCode() . ': ' . $response->getContent(false));
        }

        return $payload;
    }

    /**
     * Complete the generated XML with what is already registered on DataCite:
     * top-level elements we did not generate are kept as is, and in relatedIdentifiers
     * the entries we do not manage (e.g. version links) are kept.
     */
    private function mergeExistingDataciteXml(\SimpleXMLElement $generated, string $existingXml): void
    {
        $previous = libxml_use_internal_errors(true);
        $existing = simplexml_load_string($existingXml);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if ($existing === false) {
            return;
        }

        $target = dom_import_simplexml($generated);
        $doc = $target->ownerDocument;
        $generatedNames = [];
        foreach ($target->childNodes as $node) {
            if ($node instanceof \DOMElement) {
                $generatedNames[$node->localName] = $node;
            }
        }

        $managedRelations = ['IsCitedBy', 'IsIdenticalTo'];
        foreach (dom_import_simplexml($existing)->childNodes as $node) {
            if (!$node instanceof \DOMElement) {
                continue;
            }
            $name = $node->localName;
            if (!isset($generatedNames[$name])) {
                $target->appendChild($doc->importNode($node, true));
                continue;
            }
            if ($name === 'relatedIdentifiers') {
                foreach ($node->childNodes as $related) {
                    if (!$related instanceof \DOMElement || in_array($related->getAttribute('relationType'), $managedRelations, true)) {
                        continue;
                    }
                    $alreadyPresent = false;
                    foreach ($generatedNames[$name]->childNodes as $generatedRelated) {
                        if ($generatedRelated instanceof \DOMElement && $generatedRelated->isEqualNode($related)) {
                            $alreadyPresent = true;
                            break;
                        }
                    }
                    if (!$alreadyPresent) {
                        $generatedNames[$name]->appendChild($doc->importNode($related, true));
                    }
                }
            }
        }
    }

    private function normalizeEarthPortalKeywords(array &$metadata): void
    {
        if (!array_key_exists('earthPortalKeywords', $metadata)) {
            return;
        }
        if (!is_array($metadata['earthPortalKeywords']) || !array_is_list($metadata['earthPortalKeywords'])) {
            $this->logger->error('Invalid EarthPortal keyword verification list.');
            throw new \InvalidArgumentException('EarthPortal keyword verification must be a list of keywords.');
        }

        $keywords = $metadata['keywords'] ?? [];
        $verified = [];
        foreach ($metadata['earthPortalKeywords'] as $keyword) {
            if (!is_string($keyword)) {
                $this->logger->error('Invalid keyword in EarthPortal verification list.');
                throw new \InvalidArgumentException('EarthPortal keyword verification must contain strings.');
            }
            $keyword = trim($keyword);
            if ($keyword !== '' && in_array($keyword, $keywords, true) && !in_array($keyword, $verified, true)) {
                $verified[] = $keyword;
            }
        }
        $metadata['earthPortalKeywords'] = $verified;
    }

    /**
     * Recheck every keyword so refreshes replace legacy identifiers and stale matches.
     *
     * @return list<string>
     */
    private function resolveEarthPortalKeywords(Dataset $dataset): array
    {
        $metadata = $dataset->getMetadata();
        $keywords = (array) ($metadata['keywords'] ?? []);
        $verified = [];
        $checked = [];
        if ($keywords !== [] && $this->earthPortal === null) {
            throw new \RuntimeException('EarthPortal service is required to refresh keyword metadata.');
        }
        foreach ($keywords as $keyword) {
            if (!is_string($keyword) || trim($keyword) === '' || isset($checked[$keyword])) {
                continue;
            }
            $checked[$keyword] = true;
            if ($this->earthPortal->hasExactKeyword($keyword)) {
                $verified[] = $keyword;
            }
        }
        return $verified;
    }

    /**
     * Generate DataCite Metadata Schema 4.7 XML for a dataset.
     *
     * @param Dataset $dataset The dataset to serialize as XML
     * @return \SimpleXMLElement The complete DataCite XML document
     */
    public function generateXML(Dataset|DatasetVersioning $dataset, bool $lenient = false, ?array $earthPortalKeywords = null): \SimpleXMLElement
    {
        // Drafts, or lenient mode, never fail on missing fields.
        $required = !$lenient && $dataset->getVersion() !== 'v0';
        // Build DataCite XML using SimpleXMLElement
        $xml = new \SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><resource xmlns="http://datacite.org/schema/kernel-4" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:schemaLocation="http://datacite.org/schema/kernel-4 http://schema.datacite.org/meta/kernel-4.7/metadata.xsd"></resource>');
        $namespaces = ['xml' => 'http://www.w3.org/XML/1998/namespace'];
        $langage = $this->getMetadataValue($dataset, 'language', required: $required);
        $metadata = $dataset->getMetadata();
        if ($langage === null || $langage === '') {
            $lang = $this->toISO639('X');
        }
        else {
            $lang = $this->toISO639($metadata['language']);
        }

        // Add DOI and metadata fields to XML
        $xml->addChild('identifier', htmlspecialchars((string) $dataset->getDoi(), ENT_XML1, 'UTF-8'))->addAttribute('identifierType', 'DOI');

        // Add creators
        $creators = $xml->addChild('creators');
        foreach (($metadata['auteur'] ?? []) as $author) {
            $creator = $creators->addChild('creator');
            $creator->addChild('creatorName', htmlspecialchars(trim(($author['lastname'] ?? '') . ', ' . ($author['firstname'] ?? ''), ', ')))
            ->addAttribute('nameType', 'Personal');
            $creator->addChild('givenName', htmlspecialchars((string) ($author['firstname'] ?? ''), ENT_XML1, 'UTF-8'));
            $creator->addChild('familyName', htmlspecialchars((string) ($author['lastname'] ?? ''), ENT_XML1, 'UTF-8'));
            if (!empty($author['orcid'])) {
                $nameIdentifier = $creator->addChild('nameIdentifier', htmlspecialchars('https://orcid.org/' . $author['orcid'], ENT_XML1, 'UTF-8'));
                $nameIdentifier->addAttribute('schemeURI', 'http://orcid.org/');
                $nameIdentifier->addAttribute('nameIdentifierScheme', 'ORCID');
            }

            // Add affiliation
            try{
                if (array_key_exists('institution', $author) && !empty($author['institution'])) {
                    $affiliation = $creator->addChild('affiliation', htmlspecialchars($this->searchservice->findAffiliationName($author['institution'], $this->em)));
                    $ROR = $this->searchservice->findRor($author['institution'], $this->em);
                    if ($ROR) {
                        $affiliation->addAttribute('affiliationIdentifier', htmlspecialchars($ROR));
                        $affiliation->addAttribute('schemeURI', htmlspecialchars('https://ror.org/'));
                        $affiliation->addAttribute('affiliationIdentifierScheme', 'ROR');
                    }
                }
            } catch (\Throwable $e) {
                $this->logger->error('Failed to add affiliation for author: ' . $e->getMessage());
            }
        }

        // Add titles
        $title = $this->getMetadataValue($dataset, 'title', required: $required);
        if ($title !== null && $title !== '') {
            $titles = $xml->addChild('titles');
            $titles->addChild('title', htmlspecialchars((string) $metadata['title'], ENT_XML1, 'UTF-8'))->addAttribute('xml:lang', $lang, $namespaces['xml']);
        }

        if (!empty($metadata['subtitle'])) {
            if (!isset($titles)) {
                $titles = $xml->addChild('titles');
            }
            $subtitle = $titles->addChild('title', htmlspecialchars((string) $metadata['subtitle'], ENT_XML1, 'UTF-8'));
            $subtitle->addAttribute('xml:lang', $lang, $namespaces['xml']);
            $subtitle->addAttribute('titleType', 'Subtitle');
        }

        // Add publisher
        try{
            if (array_key_exists('publisher', $metadata) && !empty($metadata['publisher'])) {
                $publisher = $xml->addChild('publisher', htmlspecialchars($this->searchservice->findAffiliationName(intval($metadata['publisher']), $this->em)));
                $publisher->addAttribute('xml:lang', 'fr', $namespaces['xml']);
                $ROR = $this->searchservice->findRor($metadata['publisher'], $this->em);
                if($ROR) {
                    $publisher->addAttribute('publisherIdentifier', htmlspecialchars($ROR));
                    $publisher->addAttribute('publisherIdentifierScheme', 'ROR');
                    $publisher->addAttribute('schemeURI', htmlspecialchars('https://ror.org/'));
                }
            }
        } catch (\Throwable $e) {
            $this->logger->error('Failed to add publisher: ' . $e->getMessage());
        }

        // Add publication year
        $xml->addChild('publicationYear', date('Y', strtotime($dataset->getCreatedAt()->format('Y-m-d'))));

        // Add subjects: categories, keywords (with EarthPortal scheme when verified),
        // sample types and methodology keywords
        $subject = $this->getMetadataValue($dataset, 'category', required: $required);
        $hasCategories = $subject !== null && $subject !== '';
        $earthPortalKeywords ??= $metadata['earthPortalKeywords'] ?? [];
        if (!is_array($earthPortalKeywords)) {
            $earthPortalKeywords = [];
        }
        $keywords = array_values(array_filter(array_map('strval', (array) ($metadata['keywords'] ?? []))));
        $sampleTypes = array_values(array_filter(array_map('strval', (array) ($metadata['sampleType'] ?? []))));
        $methodKeywords = array_values(array_filter(array_map(
            static fn ($k) => is_array($k) ? (string) ($k['keyword'] ?? '') : '',
            (array) ($metadata['methodologyKeywords'] ?? [])
        )));
        if ($hasCategories || $keywords !== [] || $sampleTypes !== [] || $methodKeywords !== []) {
            $subjects = $xml->addChild('subjects');
            if ($hasCategories) {
                foreach($dataset->getCategories() as $category) {
                    $subjects->addChild('subject', htmlspecialchars($category->getName()))->addAttribute('xml:lang', 'en', $namespaces['xml']);
                }
            }
            foreach ($keywords as $keyword) {
                $node = $subjects->addChild('subject', htmlspecialchars($keyword, ENT_XML1, 'UTF-8'));
                if (in_array($keyword, $earthPortalKeywords, true)) {
                    $node->addAttribute('subjectScheme', 'EarthPortal');
                    $node->addAttribute('schemeURI', 'https://earthportal.eu/');
                }
            }
            foreach ($sampleTypes as $sampleType) {
                $node = $subjects->addChild('subject', htmlspecialchars($sampleType, ENT_XML1, 'UTF-8'));
                $node->addAttribute('xml:lang', $lang, $namespaces['xml']);
                $node->addAttribute('subjectScheme', 'sampleType');
            }
        }

        $namedContributorsWithType = array_filter($metadata['contributors'] ?? [], static fn ($person) =>
            is_array($person) && trim(($person['firstname'] ?? '') . ' ' . ($person['lastname'] ?? '')) !== '' && !empty($person['type'])
        );
        if ($namedContributorsWithType !== []) {
            $contributors = $xml->addChild('contributors');
            foreach ($namedContributorsWithType as $person) {
                foreach ($person['type'] as $t){
                    $contributor = $contributors->addChild('contributor');
                    
                        if($t==="Operator") $contributor->addAttribute('contributorType', 'DataCollector');
                        else if($t==="Analyst") $contributor->addAttribute('contributorType', 'DataCurator');
                        else if($t==="Referent") $contributor->addAttribute('contributorType', 'ContactPerson');
                        else $contributor->addAttribute('contributorType', 'Other');

                    $name = trim(($person['lastname'] ?? '') . ', ' . ($person['firstname'] ?? ''), ', ');
                    $contributor->addChild('contributorName', htmlspecialchars($name, ENT_XML1, 'UTF-8'))->addAttribute('nameType', 'Personal');
                    if (!empty($person['firstname'])) {
                        $contributor->addChild('givenName', htmlspecialchars($person['firstname'], ENT_XML1, 'UTF-8'));
                    }
                    if (!empty($person['lastname'])) {
                        $contributor->addChild('familyName', htmlspecialchars($person['lastname'], ENT_XML1, 'UTF-8'));
                    }
                    if (!empty($person['orcid'])) {
                        $identifier = $contributor->addChild('nameIdentifier', htmlspecialchars('https://orcid.org/' . $person['orcid'], ENT_XML1, 'UTF-8'));
                        $identifier->addAttribute('nameIdentifierScheme', 'ORCID');
                        $identifier->addAttribute('schemeURI', 'https://orcid.org/');
                    }
                    if (!empty($person['institution'])) {
                        try {
                            $affiliation = $contributor->addChild('affiliation', htmlspecialchars($this->searchservice->findAffiliationName($person['institution'], $this->em), ENT_XML1, 'UTF-8'));
                            $ror = $this->searchservice->findRor($person['institution'], $this->em);
                            if ($ror) {
                                $affiliation->addAttribute('affiliationIdentifier', htmlspecialchars($ror, ENT_XML1, 'UTF-8'));
                                $affiliation->addAttribute('affiliationIdentifierScheme', 'ROR');
                                $affiliation->addAttribute('schemeURI', 'https://ror.org/');
                            }
                        } catch (\Throwable $e) {
                            $this->logger->error('Failed to add affiliation for contributor: ' . $e->getMessage());
                        }
                    }
                }
            }
        }

        // Add date
        $dates = $xml->addChild('dates');
        if (isset($metadata['sampleDateType']) && (isset($metadata['sampleDate']) || isset($metadata['samplePeriods']))) {
            if ($metadata['sampleDateType'] === 'date') {
                foreach ($metadata['sampleDate'] as $sampleDate) {
                    $datetime = new \DateTimeImmutable($sampleDate);
                    $date = $dates->addChild('date', date('Y-m-d', strtotime($datetime->format('Y-m-d'))));
                    $date->addAttribute('dateType', 'Collected');
                }
            }
            if ($metadata['sampleDateType'] === 'period') {
                foreach ($metadata['samplePeriods'] as $sampleDate) {
                    $datetimeStart = new \DateTimeImmutable($sampleDate['start']);
                    $date = $dates->addChild('date', date('Y-m-d', strtotime($datetimeStart->format('Y-m-d'))));
                    $date->addAttribute('dateType', 'Coverage');
                    $date->addAttribute('dateInformation', 'sampledate start');

                    $datetimeEnd = new \DateTimeImmutable($sampleDate['end']);
                    $date = $dates->addChild('date', date('Y-m-d', strtotime($datetimeEnd->format('Y-m-d'))));
                    $date->addAttribute('dateType', 'Coverage');
                    $date->addAttribute('dateInformation', 'sampledate end');
                }
            }
        }
        // Add created date as accepted date and creation date
        $datetime = new \DateTimeImmutable($dataset->getCreatedAt()->format('Y-m-d'));
        $date = $dates->addChild('date', date('Y-m-d', strtotime($datetime->format('Y-m-d'))));
        $date->addAttribute('dateType', 'Accepted');
        $date = $dates->addChild('date', date('Y-m-d', strtotime($datetime->format('Y-m-d'))));
        $date->addAttribute('dateType', 'Created');
        $date = $dates->addChild('date', date('Y-m-d', strtotime($datetime->format('Y-m-d'))));
        $date->addAttribute('dateType', 'Issued');
        // Add updated date as updated date
        $datetime = new \DateTimeImmutable($dataset->getUpdatedAt()->format('Y-m-d'));
        $date = $dates->addChild('date', date('Y-m-d', strtotime($datetime->format('Y-m-d'))));
        $date->addAttribute('dateType', 'Updated');
        // Add embargo date as available date
        if(in_array('embargoDate', array_keys($metadata))){
            //$datetime = new \DateTimeImmutable($metadata['embargoDate']);
            $date = $dates->addChild('date', date('Y-m-d', strtotime($metadata['embargoDate'])));
            $date->addAttribute('dateType', 'Available');
        }

        // Add language
        if (!empty($metadata['language']) && $lang) {
            $xml->addChild('language', $lang);
        }

        // Add resource type
        $xml->addChild('resourceType', 'Dataset')->addAttribute('resourceTypeGeneral', 'Dataset');

        // Add alternate identifiers
        if (isset($metadata['grantid'])) {
            $alternateId = $xml->addChild('alternateIdentifiers');
            $alternateId->addChild('alternateIdentifier', htmlspecialchars((string) $metadata['grantid'], ENT_XML1, 'UTF-8'))->addAttribute('alternateIdentifierType', 'GRANTID');
        }

        // Add related identifiers
        $versionRelations = array_filter(
            $metadata['versionRelatedIdentifiers'] ?? [],
            static fn ($r) => is_array($r) && !empty($r['relatedIdentifier']) && !empty($r['relationType'])
        );

        if (isset($metadata['igsn']) || isset($metadata['citationDoi']) || isset($metadata['linkedPublications'])
            || !empty($metadata['swhid']) || !empty($metadata['RAiD']) || !empty($metadata['pidinst']) || $versionRelations !== []) {

            $relatedId = $xml->addChild('relatedIdentifiers');
            $citationDois = $metadata['citationDoi'] ?? [];

            if (!is_array($citationDois)) {
                $citationDois = [$citationDois];
            }

            // Extract DOI strings from both legacy string format and new object format
            $extractedDois = [];
            foreach ($citationDois as $item) {
                if (is_string($item) && !empty($item)) {
                    $extractedDois[] = $item;
                } elseif (is_array($item) && isset($item['doi']) && !empty($item['doi'])) {
                    $extractedDois[] = $item['doi'];
                }
            }

            foreach ($metadata['linkedPublications'] ?? [] as $publication) {
                if (is_array($publication) && !empty($publication['doi'])) {
                    $extractedDois[] = $publication['doi'];
                }
            }

            $extractedDois = array_values(array_unique(array_filter($extractedDois, static fn (mixed $doi): bool => is_string($doi) && $doi !== '')));

            if ($extractedDois !== []) {
                foreach ($extractedDois as $citationDoi) {
                    $relatedDOI = $relatedId->addChild('relatedIdentifier', htmlspecialchars($citationDoi, ENT_XML1, 'UTF-8'));
                    $relatedDOI->addAttribute('relatedIdentifierType', 'DOI');
                    $relatedDOI->addAttribute('relationType', 'IsCitedBy');
                }
            }
            if (isset($metadata['igsn'])) {
                $relatedIGSN = $relatedId->addChild('relatedIdentifier', htmlspecialchars((string) $metadata['igsn'], ENT_XML1, 'UTF-8'));
                $relatedIGSN->addAttribute('relatedIdentifierType', 'IGSN');
                $relatedIGSN->addAttribute('relationType', 'IsIdenticalTo');
            }

            // New in 4.7: Software Heritage identifier (relationType is an assumption, adjust if needed)
            if (!empty($metadata['swhid'])) {
                $relatedSWHID = $relatedId->addChild('relatedIdentifier', htmlspecialchars((string) $metadata['swhid'], ENT_XML1, 'UTF-8'));
                $relatedSWHID->addAttribute('relatedIdentifierType', 'SWHID');
                $relatedSWHID->addAttribute('relationType', 'IsSupplementedBy');
            }

            // New in 4.7: Research Activity Identifier (relationType is an assumption, adjust if needed)
            if (!empty($metadata['RAiD'])) {
                $relatedRAiD = $relatedId->addChild('relatedIdentifier', htmlspecialchars((string) $metadata['RAiD'], ENT_XML1, 'UTF-8'));
                $relatedRAiD->addAttribute('relatedIdentifierType', 'RAiD');
                $relatedRAiD->addAttribute('relationType', 'IsPartOf');
            }

            // PIDINST instrument identifier (relationType is an assumption, adjust if needed)
            if (!empty($metadata['pidinst'])) {
                $pid = trim((string) $metadata['pidinst']);
                $pidType = str_starts_with($pid, 'http') ? 'URL'
                    : (preg_match('#^10\.\d{4,9}/#', $pid) ? 'DOI' : 'Handle');
                $relatedInst = $relatedId->addChild('relatedIdentifier', htmlspecialchars($pid, ENT_XML1, 'UTF-8'));
                $relatedInst->addAttribute('relatedIdentifierType', $pidType);
                $relatedInst->addAttribute('relationType', 'Other');
                $relatedInst->addAttribute('resourceTypeGeneral', 'Instrument');
            }

            foreach ($versionRelations as $rel) {
                $relatedVersion = $relatedId->addChild(
                    'relatedIdentifier',
                    htmlspecialchars($rel['relatedIdentifier'], ENT_XML1, 'UTF-8')
                );
                $relatedVersion->addAttribute('relatedIdentifierType', $rel['relatedIdentifierType'] ?: 'DOI');
                $relatedVersion->addAttribute('relationType', $rel['relationType']);
                if (!empty($rel['resourceTypeGeneral'])) {
                    $relatedVersion->addAttribute('resourceTypeGeneral', $rel['resourceTypeGeneral']);
                }
            }
        }

        // Add format and sizes
        $doc = $this->getMetadataValue($dataset, 'doc', required: $required);
        if ($doc !== null && $doc !== '') {
            $xml->addChild('formats');
            $formats = [];
            foreach($dataset->getDoc() as $file) {
                $format = pathinfo($file['original'], PATHINFO_EXTENSION);
                if (!in_array($format, $formats)) {
                    $formats[] = $format;
                    $xml->formats->addChild('format', $format);
                }
            }


            $sizesNode = $xml->addChild('sizes');
            $sizes = [];
            $units = ['B', 'KB', 'MB', 'GB', 'TB'];
            foreach ($dataset->getDoc() as $file) {
                $path = $file['url'] ?? null;
                if (!is_string($path) || $path === '' || !is_file($path)) {
                    continue; // missing or non-local file: skip instead of failing
                }
                $bytes = filesize($path);
                if ($bytes !== false) {
                    $sizes[] = $bytes . ' bytes';
                }
            }

            if ($sizes !== []) {
                foreach ($sizes as $size) {
                    $size=(int)$size;
                    $i = 0;
                    while ($size >= 1024 && $i < count($units) - 1) {
                        $size /= 1024;
                        $i++;
                    }
                    $sizesNode->addChild('size', round($size, 2) . ' ' . $units[$i]);
                }
            }
        }


        // Add version
        $version = str_replace('v', '', $dataset->getVersion());
        if (!str_contains($version, '.')) $version = $version . '.0';
        $xml->addChild('version', $version);

        // Add rights
        $rights = $this->getMetadataValue($dataset, 'license', required: $required);
        if ($rights !== null && $rights !== '') {
            $rightsList = $xml->addChild('rightsList');
            $licence = $this->getLicenseInfo($metadata['license']);
            if ($licence) {
                $rights = $rightsList->addChild('rights', $licence['name']);
                $rights->addAttribute('schemeURI', $licence['schemeURI']);
                $rights->addAttribute('rightsIdentifierScheme', $licence['rightsIdentifierScheme']);
                $rights->addAttribute('rightsIdentifier', $licence['identifier']);
                $rights->addAttribute('rightsURI', $licence['uri']);
            }
        }

        // Add description
        $desc = $this->getMetadataValue($dataset, 'description', required: $required);
        if (($desc !== null && $desc !== '') || !empty($metadata['methodologyKeywords']) || !empty($metadata['methodologyAcronyms']) || isset($metadata['additionalFields']) || isset($metadata['project'])) {
            $descriptions = $xml->addChild('descriptions');
            if ($desc !== null && $desc !== '') {
                $description = $descriptions->addChild('description', htmlspecialchars($metadata['description']));
                $description->addAttribute('xml:lang', $lang, $namespaces['xml']);
                $description->addAttribute('descriptionType', 'Abstract');
            }
            if (!empty($metadata['methodologyKeywords'])) {
                foreach ($metadata['methodologyKeywords'] as $keyword) {
                    $methodDesc = $descriptions->addChild('description', htmlspecialchars($keyword['keyword'] . ' - ' . ($keyword['description'])));
                    $methodDesc->addAttribute('xml:lang', $lang, $namespaces['xml']);
                    $methodDesc->addAttribute('descriptionType', 'Methods');
                }
            }
            if (!empty($metadata['methodologyAcronyms'])) {
                foreach ($metadata['methodologyAcronyms'] as $acronym) {
                    $acronymDesc = $descriptions->addChild('description', htmlspecialchars($acronym['acronym'] . ' - ' . ($acronym['description'])));
                    $acronymDesc->addAttribute('xml:lang', $lang, $namespaces['xml']);
                    $acronymDesc->addAttribute('descriptionType', 'Other');
                }
            }
            if (isset($metadata['project'])) {
                $fieldDesc = $descriptions->addChild('description', 'Project' . ' - ' . htmlspecialchars(($metadata['project'])));
                $fieldDesc->addAttribute('xml:lang', $lang, $namespaces['xml']);
                $fieldDesc->addAttribute('descriptionType', 'Other');
            }
            if (isset($metadata['additionalFields'])) {
                foreach ($metadata['additionalFields'] as $field) {
                    $fieldDesc = $descriptions->addChild('description', htmlspecialchars($field['name'] . ' - ' . ($field['value'])));
                    $fieldDesc->addAttribute('xml:lang', $lang, $namespaces['xml']);
                    $fieldDesc->addAttribute('descriptionType', 'Other');
                }
            }
        }

        // Add geolocation
        if (!empty($metadata['samplingPoints'])) {
            $geoLocations = null;

            foreach ($metadata['samplingPoints'] as $point) {
                $system    = $point['coordinateSystem'] ?? null;
                $longitude = $point['longitude'] ?? '';
                $latitude  = $point['latitude'] ?? '';

                if ($longitude === '' || $latitude === '') {
                    continue;
                }

                if ($system === 'WGS84 Greenwich') {
                    $lon = $longitude;
                    $lat = $latitude;
                } else {
                    $newCoordinate = $this->searchservice->convertPointToWGS84((float) $latitude, (float) $longitude, $system);
                    if (!$newCoordinate) {
                        continue;
                    }
                    $lon = $newCoordinate['longitude'];
                    $lat = $newCoordinate['latitude'];
                }

                // Create the parent only when we have a first valid point
                $geoLocations ??= $xml->addChild('geoLocations');

                $geoLocation = $geoLocations->addChild('geoLocation');
                $geoLocation->addChild('geoLocationPlace', htmlspecialchars($point['name']));
                $geopoint = $geoLocation->addChild('geoLocationPoint');
                $geopoint->addChild('pointLongitude', $lon);
                $geopoint->addChild('pointLatitude', $lat);
            }
        }

        // Add funding reference (use plural 'fundings' as provided by form)
        if (!empty($metadata['fundings']) && is_array($metadata['fundings'])) {
            $xml->addChild('fundingReferences');
            foreach ($metadata['fundings'] as $fund) {
                $fundingReference = $xml->fundingReferences->addChild('fundingReference');
                $fundingReference->addChild('funderName', htmlspecialchars($this->searchservice->findAffiliationName($fund, $this->em)));
                $funderROR = $this->searchservice->findRor($fund, $this->em);
                if ($funderROR) {
                    $fundingReference->addChild('funderIdentifier', htmlspecialchars($funderROR))->addAttribute('funderIdentifierType', 'ROR');
                }
            }
        }

        return $xml;
    }

    /**
     * Fetch a metadata field, enforcing presence when required — unless
     * this is a v0 (draft) dataset, where required fields may be skipped.
     *
     * @throws \RuntimeException if $key is required, missing/empty, and version !== 'v0'
     */
    private function getMetadataValue(Dataset|DatasetVersioning $dataset, string $key, bool $required = false): mixed
    {
        if ($key === 'category'){
            $categories = $dataset->getCategories()->toArray();
            if (empty($categories)) {
                if ($required && $dataset->getVersion() !== 'v0') {
                    throw new \RuntimeException(sprintf(
                        'Missing required metadata field "%s" for dataset %s (version %s)',
                        $key,
                        $dataset->getDoi() ?? $dataset->getId(),
                        $dataset->getVersion()
                    ));
                }
                return null;
            }
            return array_map(fn($category) => $category->getName(), $categories);
        }
        if ($key === 'doc'){
            $docs = $dataset->getDoc();
            if (empty($docs)) {
                if ($required && $dataset->getVersion() !== 'v0') {
                    throw new \RuntimeException(sprintf(
                        'Missing required metadata field "%s" for dataset %s (version %s)',
                        $key,
                        $dataset->getDoi() ?? $dataset->getId(),
                        $dataset->getVersion()
                    ));
                }
                return null;
            }
            return $docs;
         }

        $metadata = $dataset->getMetadata();
        $value = $metadata[$key] ?? null;

        $isEmpty = $value === null
            || $value === ''
            || (is_array($value) && empty($value));

        if ($isEmpty && $required && $dataset->getVersion() !== 'v0') {
            throw new \RuntimeException(sprintf(
                'Missing required metadata field "%s" for dataset %s (version %s)',
                $key,
                $dataset->getDoi() ?? $dataset->getId(),
                $dataset->getVersion()
            ));
        }

        return $value;
    }

    /**
     * Convert a language name to its ISO 639-1 code.
     *
     * @param string $language Full language name (case-insensitive)
     * @return string|false The two-letter ISO 639-1 code, or false if not found
     */
    private function toISO639(string $language)
    {
        // Simple mapping of common languages to ISO 639-1 codes
        $mapping = [
            'english' => 'en',
            'french' => 'fr',
            'spanish' => 'es',
            'german' => 'de',
            'chinese' => 'zh',
            'japanese' => 'ja',
            'russian' => 'ru',
            'italian' => 'it',
            'portuguese' => 'pt',
            'dutch' => 'nl',
        ];
        if ((!is_string($language) || trim($language) === '')) {
            return false;
        }
        if (preg_match('/^[a-z]{2}$/i', $language)) {
            return strtolower($language);
        }
        $lowerLang = strtolower($language);
        return $mapping[$lowerLang] ?? false;
    }

    /**
     * Look up license metadata (name, identifier, URI, scheme) by license name.
     * Supports Creative Commons variants: Attribution, Commons, ShareAlike, Noncommercial, NoDerivatives.
     *
     * @param string $licenceName The license name possibly containing multiple keywords
     * @return array Array of matching license info arrays
     */
    private function getLicenseInfo(string $licenceName): array
    {
        // Simple mapping of common licenses to their identifiers and URIs
        $mapping = [
            'Creative Commons zero Universal' => [
                'name' => 'Creative Commons Zero v1.0 Universal',
                'identifier' => 'CC0-1.0',
                'uri' => 'https://creativecommons.org/publicdomain/zero/1.0/',
                'schemeURI' => 'https://spdx.org/licenses/',
                'rightsIdentifierScheme' => 'SPDX',
            ],
            'Creative Commons Attribution Alone' => [
                'name' => 'Creative Commons Attribution 4.0 International',
                'identifier' => 'CC-BY-4.0',
                'uri' => 'https://creativecommons.org/licenses/by/4.0/',
                'schemeURI' => 'https://spdx.org/licenses/',
                'rightsIdentifierScheme' => 'SPDX',
            ],
            'Creative Commons Attribution + ShareAlike' => [
                'name' => 'Creative Commons Attribution ShareAlike 4.0 International',
                'identifier' => 'CC-BY-SA-4.0',
                'uri' => 'https://creativecommons.org/licenses/by-sa/4.0/',
                'schemeURI' => 'https://spdx.org/licenses/',
                'rightsIdentifierScheme' => 'SPDX',
            ],
            'Creative Commons Attribution + NonCommercial' => [
                'name' => 'Creative Commons Attribution NonCommercial 4.0 International',
                'identifier' => 'CC-BY-NC-4.0',
                'uri' => 'https://creativecommons.org/licenses/by-nc/4.0/',
                'schemeURI' => 'https://spdx.org/licenses/',
                'rightsIdentifierScheme' => 'SPDX',
            ],
            'Creative Commons Attribution + NoDerivatives' => [
                'name' => 'Creative Commons Attribution NoDerivatives 4.0 International',
                'identifier' => 'CC-BY-ND-4.0',
                'uri' => 'https://creativecommons.org/licenses/by-nd/4.0/',
                'schemeURI' => 'https://spdx.org/licenses/',
                'rightsIdentifierScheme' => 'SPDX',
            ],
            'Creative Commons Attribution + NonCommercial + ShareAlike' => [
                'name' => 'Creative Commons Attribution NonCommercial ShareAlike 4.0 International',
                'identifier' => 'CC-BY-NC-SA-4.0',
                'uri' => 'https://creativecommons.org/licenses/by-nc-sa/4.0/',
                'schemeURI' => 'https://spdx.org/licenses/',
                'rightsIdentifierScheme' => 'SPDX',
            ],
            'Creative Commons Attribution + NonCommercial + NoDerivatives' => [
                'name' => 'Creative Commons Attribution NonCommercial NoDerivatives 4.0 International',
                'identifier' => 'CC-BY-NC-ND-4.0',
                'uri' => 'https://creativecommons.org/licenses/by-nc-nd/4.0/',
                'schemeURI' => 'https://spdx.org/licenses/',
                'rightsIdentifierScheme' => 'SPDX',
            ],

        ];
    

        $licences = $mapping[$licenceName] ?? [];


        return $licences;
    }

    /**
     * Send a dataset deletion request email to all admins.
     *
     * @param string $datasetId The dataset identifier
     * @param string $message   The reason message from the requesting user
     * @param string $email     Email of the user requesting deletion
     * @return string JSON-encoded status response
     */
    public function deleteRequest(string $datasetId, string $message, string $email): string
    {
        $dataset = $this->datasetRepository->find($datasetId);
        if (!$dataset) {
            $this->logger->error('Dataset not found for deletion request: ' . $datasetId);
            return json_encode(['status' => 'dataset not found']);
        }
        $datasetDOI = $dataset->getDOI();
        // Use MailService to send deletion request email to admin
        $this->mailService->sendDatasetDeletionRequest($datasetDOI, $message, $email);
        return json_encode(['status' => 'mail sent']);
    }

    /**
     * Deactivate (soft-delete) a dataset: archive it, hide the DOI on DataCite,
     * and notify admins and authors via email.
     *
     * @param Dataset $dataset The dataset to deactivate
     * @return bool True on success, false on failure
     */
    public function delete(Dataset $dataset): bool
    {
        // deactivate dataset (save it in deactivate table and remove it from dataset table)
        $authors=$dataset->getUsers()->toArray();
        $doi=$dataset->getDoi();
        try{
            $this->datasetRepository->saveDeactivated($dataset);

            // deactivate the DOI
            try {
                $metadataEndpoint = $_ENV['DATACITE_URL'] . 'dois/' . $doi;
                $metadataResponse = $this->httpClient->request('PUT', $metadataEndpoint, [
                    'json' => [
                        'data' => [
                            "type" => "dois",
                            "attributes" => [
                                "event" => "hide"
                            ]
                        ]
                    ],
                    'auth_basic' => DataCiteAuth::getAuthConfig(),
                    'timeout' => 30,
                ]);

                // Check the response
                if ($metadataResponse->getStatusCode() !== 200) {
                    $this->logger->error('Failed to deactivate DOI with DataCite. Response: ' . $metadataResponse->getContent(false));
                    throw new InternalErrorException();
                }
            } catch (\Exception $e) {
                $this->logger->error('Failed to deactivate DOI for dataset #' . $dataset->getId() . ': ' . $e->getMessage());
            }

            // send mail to admin and each author to inform about the deletion
            $this->mailService->sendDatasetDeletionConfirmation($doi, $authors);
        }catch(\Exception $e){
            $this->logger->error('Failed to delete dataset #' . $dataset->getId() . ': ' . $e->getMessage());
            return false;
        }

        return true;
    }

    /**
     * Generate Dublin Core (oai_dc) XML metadata for a dataset.
     * Maps DataCite-style metadata to Dublin Core elements.
     *
     * @param Dataset $dataset The dataset to serialize
     * @return SimpleXMLElement The Dublin Core XML document
     */
    public function generateDublinCore(Dataset|DatasetVersioning $dataset): SimpleXMLElement
    {
        $namespaces = ['xml' => 'http://www.w3.org/XML/1998/namespace'];
        $lang = $this->toISO639($dataset->getMetadata()['language'] ?? '');

        $rootXml = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<oai_dc:dc xmlns:oai_dc="http://www.openarchives.org/OAI/2.0/oai_dc/"'
            . ' xmlns:dc="http://purl.org/dc/elements/1.1/"'
            . ' xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"'
            . ' xsi:schemaLocation="http://www.openarchives.org/OAI/2.0/oai_dc/ http://www.openarchives.org/OAI/2.0/oai_dc.xsd"></oai_dc:dc>';

        $xml = new \SimpleXMLElement($rootXml);

        $addDC = function(string $name, string $value) use ($xml, $namespaces, $lang) {
            if ($value === null || $value === '') return null;
            $child = $xml->addChild('dc:' . $name, htmlspecialchars($value), 'http://purl.org/dc/elements/1.1/');
            // set xml:lang when meaningful
            if (!empty($lang)) {
                $child->addAttribute('xml:lang', $lang, $namespaces['xml']);
            }
            return $child;
        };

        $meta = $dataset->getMetadata() ?? [];

        // Identifiers: DOI first
        if ($dataset->getDoi()) {
            $xml->addChild('dc:identifier', 'doi:' . trim($dataset->getDoi()), 'http://purl.org/dc/elements/1.1/');
        }

        // Other identifiers (citation DOI, igsn, grantid, pidinst, swhid...)
        foreach (['grantid','pidinst','swhid', 'RAiD'] as $idkey) {
            if (array_key_exists($idkey,$meta) && !empty($meta[$idkey])) {
                $xml->addChild('dc:identifier', htmlspecialchars((string)$meta[$idkey]), 'http://purl.org/dc/elements/1.1/');
            }
        }

        // Titles (title + subtitle)
        if (array_key_exists('title',$meta) && !empty($meta['title'])) {
            $addDC('title', $meta['title']);
        }
        if (array_key_exists('subtitle',$meta) && !empty($meta['subtitle'])) {
            $addDC('title', $meta['subtitle']);
        }

        // Creators (authors)
        foreach (($meta['auteur'] ?? []) as $author) {
            $name = trim((($author['lastname'] ?? '') . ', ' . ($author['firstname'] ?? '')));
            if ($name !== ',') $xml->addChild('dc:creator', htmlspecialchars($name), 'http://purl.org/dc/elements/1.1/');
        }

        // Publisher
        try{
            if (array_key_exists('publisher',$meta) && !empty($meta['publisher'])) {
                $publisherName = $this->searchservice->findAffiliationName(intval($meta['publisher']), $this->em) ?? $meta['publisher'];
                $xml->addChild('dc:publisher', htmlspecialchars($publisherName), 'http://purl.org/dc/elements/1.1/');
            }
        } catch (\Exception $e) {
            $this->logger->error('Failed to retrieve publisher name for ID ' . ($meta['publisher'] ?? 'unknown') . ': ' . $e->getMessage());
        }

        // Date: use publicationYear (createdAt) and sample dates as additional coverage/date entries
        $pubYear = date('Y', strtotime($dataset->getCreatedAt()->format('Y-m-d')));
        if ($pubYear) $xml->addChild('dc:date', $pubYear, 'http://purl.org/dc/elements/1.1/');

        if (array_key_exists('sampleDateType',$meta) && array_key_exists('sampleDate',$meta) && !empty($meta['sampleDateType']) && !empty($meta['sampleDate'])) {
            // Add date
            if (isset($dataset->getMetadata()['sampleDateType']) && isset($dataset->getMetadata()['sampleDate'])) {
                if ($dataset->getMetadata()['sampleDateType'] === 'date') {
                    foreach ($dataset->getMetadata()['sampleDate'] as $sampleDate) {
                        $xml->addChild('dc:coverage', date('Y-m-d', strtotime($sampleDate)), 'http://purl.org/dc/elements/1.1/');
                    }
                }
                if ($dataset->getMetadata()['sampleDateType'] === 'period') {
                    foreach ($dataset->getMetadata()['sampleDateStart'] as $sampleDateStart) {
                        $xml->addChild('dc:coverage', date('Y-m-d', $sampleDateStart), 'http://purl.org/dc/elements/1.1/');
                    }
                    foreach ($dataset->getMetadata()['sampleDateEnd'] as $sampleDateEnd) {
                        $xml->addChild('dc:coverage', date('Y-m-d', $sampleDateEnd), 'http://purl.org/dc/elements/1.1/');
                    }
                }
            }
        }

        // Language
        if (array_key_exists('language',$meta) && !empty($meta['language'])) {
            $xml->addChild('dc:language', htmlspecialchars($meta['language']), 'http://purl.org/dc/elements/1.1/');
        }

        // Subjects: categories + subjects/keywords
        foreach ($dataset->getCategories() as $category) {
            $xml->addChild('dc:subject', htmlspecialchars($category->getName()), 'http://purl.org/dc/elements/1.1/');
        }
        foreach (($meta['keywords'] ?? []) as $kw) {
            $xml->addChild('dc:subject', htmlspecialchars(is_array($kw) ? ($kw['keyword'] ?? '') : $kw), 'http://purl.org/dc/elements/1.1/');
        }
        foreach (($meta['methodologyKeywords'] ?? []) as $mk) {
            $xml->addChild('dc:subject', htmlspecialchars(is_array($mk) ? ($mk['keyword'] ?? '') : $mk), 'http://purl.org/dc/elements/1.1/');
        }

        // Description(s)
        if (array_key_exists('description',$meta) && !empty($meta['description'])) {
            $xml->addChild('dc:description', htmlspecialchars($meta['description']), 'http://purl.org/dc/elements/1.1/');
        }
        if (array_key_exists('methodologyAcronyms',$meta) && !empty($meta['methodologyAcronyms'])) {
            foreach ($meta['methodologyAcronyms'] as $ac) {
                $xml->addChild('dc:description', htmlspecialchars(is_array($ac) ? ($ac['acronym'] . ' - ' . ($ac['description'] ?? '')) : $ac), 'http://purl.org/dc/elements/1.1/');
            }
        }
        if (array_key_exists('sampleType',$meta) && !empty($meta['sampleType'])) {
            if (!empty($dataset->getMetadata()['sampleType'])){
            foreach ($dataset->getMetadata()['sampleType'] as $sampleType) {
                $desc = $xml->addChild('dc:description', htmlspecialchars('sampleType: ' . $sampleType), 'http://purl.org/dc/elements/1.1/');
                $desc->addAttribute('xml:lang', $lang, $namespaces['xml']);
                $desc->addAttribute('descriptionType', 'Abstract');
            }
        }
        }
        // include swhid/pidinst as descriptions if present
        foreach (['swhid','pidinst', 'RAiD'] as $k) {
            if (!empty($meta[$k])) {
                $xml->addChild('dc:description', htmlspecialchars($k . ': ' . $meta[$k]), 'http://purl.org/dc/elements/1.1/');
            }
        }

        // Formats (file extensions)
        $formats = [];
        foreach ($dataset->getDoc() as $file) {
            $format = pathinfo($file['original'] ?? ($file['name'] ?? ''), PATHINFO_EXTENSION);
            if ($format && !in_array($format, $formats)) {
                $formats[] = $format;
                $xml->addChild('dc:format', htmlspecialchars($format), 'http://purl.org/dc/elements/1.1/');
            }
        }

        // Rights / license(s)
        if (array_key_exists('license',$meta) && !empty($meta['license'])) {
            $licence = $this->getLicenseInfo($meta['license']);
        }
        if (!empty($licence)) {
            $xml->addChild('dc:rights', htmlspecialchars($licence['name'] ?? ($licence['uri'] ?? '')), 'http://purl.org/dc/elements/1.1/');
        }

        // Coverage / geoLocation: include place and lat/lon aggregated as coverage strings
        if (array_key_exists('samplingPoints',$meta) && !empty($meta['samplingPoints'])) {
            foreach ($meta['samplingPoints'] as $point) {
                $place = $point['name'] ?? '';
                $coords = (isset($point['latitude']) && isset($point['longitude'])) ? ($point['latitude'] . ',' . $point['longitude']) : '';
                $cov = trim($place . ($coords ? ' (' . $coords . ')' : ''));
                if ($cov) $xml->addChild('dc:coverage', htmlspecialchars($cov), 'http://purl.org/dc/elements/1.1/');
            }
        }

        // Relations: related identifiers and funding as relation entries
        if (array_key_exists('citationDoi',$meta) && !empty($meta['citationDoi'])) {
            $citationDois = $meta['citationDoi'];
            if (!is_array($citationDois)) {
                $citationDois = [$citationDois];
            }
            foreach ($citationDois as $citationDoi) {
                if (empty($citationDoi)) {
                    continue;
                }
                $xml->addChild('dc:relation', htmlspecialchars((string)$citationDoi['doi']), 'http://purl.org/dc/elements/1.1/');
            }
        }
        if (array_key_exists('igsn',$meta) && !empty($meta['igsn'])) {
            $xml->addChild('dc:relation', htmlspecialchars((string)$meta['igsn']), 'http://purl.org/dc/elements/1.1/');
        }
        if (array_key_exists('fundings',$meta) && !empty($meta['fundings'])) {
            foreach ($meta['fundings'] as $fund) {
                $funderName = $this->searchservice->findAffiliationName($fund, $this->em) ?? (string)$fund;
                $xml->addChild('dc:relation', htmlspecialchars('funded by: ' . $funderName), 'http://purl.org/dc/elements/1.1/');
            }
        }

        // Version: include as a description
        if (!empty($dataset->getVersion())) {
            $xml->addChild('dc:description', htmlspecialchars('Version: ' . $dataset->getVersion()), 'http://purl.org/dc/elements/1.1/');
        }

        return $xml;
    }

    /**
     * Record a review decision (approve or reject) for a dataset.
     * Updates the reviewed status, records the reviewer, and sends notification emails.
     *
     * @param Dataset     $dataset  The dataset being reviewed
     * @param bool        $status   True to approve, false to reject
     * @param string      $reviewer Reviewer's email address
     * @param string|null $message  Optional rejection message
     * @throws \RuntimeException If the reviewer user is not found
     */
    public function review(Dataset $dataset, bool $status, string $reviewer, ?string $message=""): void
    {
        // Update dataset status based on review decision
        $dataset->setReviewed($status);

        // Fetch reviewer user entity
        $reviewer_user = $this->em->getRepository(User::class)->findOneBy(['email' => $reviewer]);
        if(!$reviewer_user) {
            $this->logger->error('Reviewer with ID ' . $reviewer . ' not found.');
            throw new UserNotFoundException();
        };

        $reviewer_name = $reviewer_user->getFirstName() . ' ' . $reviewer_user->getName();
        $dataset->setReviewedBy($reviewer_name);
        $dataset->setReviewedAt(new \DateTimeImmutable());

        $this->em->persist($dataset);
        $this->em->flush();

        try{
            if ($status) {
                $this->mailService->sendDatasetReviewNotification($dataset, $status, null);
            }
            else {
                $this->mailService->sendDatasetReviewNotification($dataset, $status, $message);
            }
        } catch (\Exception $e) {
            $this->logger->error('Failed to send review notification email for dataset #' . $dataset->getId() . ': ' . $e->getMessage());
            throw new InternalErrorException();
        }

    }

    /**
     * Find users who subscribed to the authors or domains of a dataset and notify them.
     * Subscription format on User: ['authors' => ["1","2"], 'domains' => ["15","16"]]
     *
     * @param Dataset $dataset
     * @return void
     */
    public function notifySubscribers(Dataset $dataset, bool $notifyOpen = false): void
    {
        // Collect target author ids (from associated User entities on the dataset)
        $targetAuthorIds = [];
        foreach ($dataset->getUsers()->toArray() as $authorUser) {
            if ($authorUser instanceof User && $authorUser->getId()) {
                $targetAuthorIds[] = (string) $authorUser->getId();
            }
        }

        // Collect target domain/category ids
        $targetDomainIds = [];
        foreach ($dataset->getCategories()->toArray() as $cat) {
            if (method_exists($cat, 'getId') && $cat->getId()) {
                $targetDomainIds[] = (string) $cat->getId();
            }
        }

        // Query users who subscribed to any of the target authors or categories
        $emailsToNotify = [];

        if (!empty($targetAuthorIds) || !empty($targetDomainIds)) {
            $qb = $this->em->createQueryBuilder();
            $qb->select('u')
                ->from(User::class, 'u')
                ->leftJoin('u.subscribedUsers', 'su')
                ->leftJoin('u.subscribedCategories', 'sc');

            $orX = $qb->expr()->orX();
            if (!empty($targetAuthorIds)) {
                $orX->add($qb->expr()->in('su.id', ':authorIds'));
                $qb->setParameter('authorIds', $targetAuthorIds);
            }
            if (!empty($targetDomainIds)) {
                $orX->add($qb->expr()->in('sc.id', ':domainIds'));
                $qb->setParameter('domainIds', $targetDomainIds);
            }

            $qb->where($orX);

            $subscribedUsers = $qb->getQuery()->getResult();

            foreach ($subscribedUsers as $user) {
                // Skip user already in the subscription list
                if (in_array($user->getEmail(), array_column($emailsToNotify, 'email'), true)) continue;
                // Skip users without an email
                if (!$user || !$user->getEmail()) continue;
                // Don't notify the dataset authors themselves
                if (in_array((string)$user->getId(), $targetAuthorIds, true)) continue;

                // Determine which subscription type triggered the notification
                $filteredAuthors = array_filter(
                    $user->getSubscribedUsers()->toArray(),
                    fn(User $u) => in_array((string) $u->getId(), $targetAuthorIds, true)
                );
                $filteredAuthors = array_map(
                    fn(User $u) => trim($u->getFirstname() . ' ' . $u->getName()),
                    $filteredAuthors
                );

                $filteredCategories = array_filter(
                    $user->getSubscribedCategories()->toArray(),
                    fn(Category $c) => in_array((string) $c->getId(), $targetDomainIds, true)
                );
                $filteredCategories = array_map(
                    fn(Category $c) => $c->getName(),
                    $filteredCategories
                );
                $emailsToNotify[] = ['email' => $user->getEmail(), 'authors' => array_values($filteredAuthors), 'categories' => array_values($filteredCategories)];
            }
        }
        if (!empty($emailsToNotify)) {
            $this->mailService->sendDatasetSubscriptionNotification($dataset, $emailsToNotify, $notifyOpen);
        }
    }

    /**
     * Fetch datasets eligible for review by a given reviewer.
     * Admins receive all non-draft datasets; reviewers receive datasets
     * matching their research field categories.
     *
     * @param string                 $reviewer      Reviewer's user ID
     * @return array Array of Dataset entities available for review
     * @throws \RuntimeException If the reviewer is not found or has no research field
     */
    public function fetchReview(string $reviewer, ?bool $reviewed, int $offset, int $limit): array
    {
        $user = $this->em->getRepository(User::class)->find($reviewer);
        if (!$user) {
            throw new UserNotFoundException();
        }

        $isAdmin = in_array('ROLE_ADMIN', $user->getRoles(), true);

        $boolQuery = new BoolQuery();
        $boolQuery->addMustNot(new Term(['version' => 'v0']));

        if (!$isAdmin) {
            $categories = $user->getResearchField();
            if (!$categories) {
                throw new InternalErrorException();
            }

            $categoryBool = new BoolQuery();
            foreach ((array) $categories as $cat) {
                $categoryBool->addShould(new Term(['metadata.category' => $cat]));
            }
            $categoryBool->setMinimumShouldMatch(1);

            $boolQuery->addMust($categoryBool);
            $boolQuery->addMustNot(new Term(['metadata.auteur.email' => $user->getEmail()]));
        }

        $query = new Query($boolQuery);
        $query->setSize(self::MAX_ID_COLLECTIONSIZE);
        $query->setSource(false);
        $query->setSort([['id' => ['order' => 'asc']]]);

        $ids = array_map(fn($h) => $h->getId(), $this->client->getIndex('data')->search($query->toArray())->getResults());

        if (!$ids) {
            return ['items' => [], 'total' => 0];
        }

        $qb = $this->em->getRepository(Dataset::class)->createQueryBuilder('d')
            ->where('d.id IN (:ids)')->setParameter('ids', $ids);

        if ($reviewed !== null) {
            $qb->andWhere('d.reviewed = :r')->setParameter('r', $reviewed);
        }

        $total = (int) (clone $qb)
            ->select('COUNT(d.id)')
            ->getQuery()
            ->getSingleScalarResult();

        $items = $qb->orderBy('d.CreatedAt', 'DESC')
            ->setFirstResult($offset)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return ['items' => $items, 'total' => $total];
    }

    /**
     * Fetch detailed information for a specific dataset for review options.
     * 
     * @param string $reviewer  Reviewer's user ID
     * @param string $datasetId Dataset ID to fetch details for
     * @return array Associative array containing 'fields' and 'files' for the dataset
     * @throws \RuntimeException If the reviewer is not found, has no research field, or if the dataset is not found or access is denied
     */
    public function fetchDetails(string $reviewer, string $datasetId): array
    {
        $UserReviewer = $this->em->getRepository(User::class)->findOneBy(['id' => $reviewer]);
        if(!$UserReviewer) {
            $this->logger->error('Reviewer with ID ' . $reviewer . ' not found.');
            throw new UserNotFoundException();
        }
        $reviewerCategory = $UserReviewer ? $UserReviewer->getResearchField() : null;

        if(!$reviewerCategory) {
            $this->logger->error('Reviewer with ID ' . $reviewer . ' has no research field defined.');
            throw new InternalErrorException();
        }

        // Fetch the dataset by ID
        $dataset = $this->datasetRepository->find($datasetId);
        if (!$dataset) {
            $this->logger->error('Dataset with ID ' . $datasetId . ' not found.');
            throw new InternalErrorException();
        }

        // Check if the reviewer is an admin or has a matching research field
        if (in_array('ROLE_ADMIN', $UserReviewer->getRoles()) || in_array($dataset->getCategories()->first()->getId(), (array)$reviewerCategory)) {
            $fields = [];
            foreach ($dataset->getMetadata() as $key => $value) {
                $fields[] = $key;
            }
            $files = array_column($dataset->getDoc(), 'original');
            
        
        return ['fields' => $fields, 'files' => $files];
        } else {
            $this->logger->error('Reviewer with ID ' . $reviewer . ' does not have access to dataset ID ' . $datasetId);
            throw new AuthenticationException('Access denied: Reviewer does not have access to this dataset');
        }
    }

    /**
     * Grant access to a dataset for a user, either by email (generating a token) or by user ID (adding to access list).
     * 
     * @param string $datasetDoi
     * @param string $userId  User asking for access
     */
    public function grantAccess(string $datasetDoi, string $userId): void
    {

        $userRepo = $this->em->getRepository(User::class);;
        $tokenRepo = $this->em->getRepository(DatasetTokenAccess::class);
        if (!$datasetDoi) {
            throw new \InvalidArgumentException('Missing datasetDoi');
        }

        if (!$userId) {
            throw new \InvalidArgumentException('Missing userId');
        }
        $dataset = $this->datasetRepository->findOneBy(['DOI' => $datasetDoi]);
        if (!$dataset) {
            $this->logger->error('Dataset with DOI ' . $datasetDoi . ' not found.');
            throw new \Exception('Dataset with DOI ' . $datasetDoi . ' not found.');
        }
        $datasetId = $dataset->getId();

        // check if userId is an email and generate token access if so
        if (str_contains($userId, "@")) {
            // Check whether this email already has a token for the dataset.
            $existingToken = $tokenRepo->findOneBy([
                'email' => $userId,
                'datasetId' => (int) $datasetId,
            ]);
            if ($existingToken) {
                $this->logger->error('User with email ' . $userId . ' already has access to dataset ID ' . $datasetId);
                throw new InternalErrorException();
            }
            
            $rawToken = bin2hex(random_bytes(16));
            $token = new DatasetTokenAccess();
            $token->setDatasetId($datasetId);
            $token->setEmail($userId);
            $token->setName('Access token for ' . $userId);
            $token->setCreatedAt(new \DateTimeImmutable());
            $token->setToken(hash("Sha256",$rawToken));
            $this->em->persist($token);
            $this->em->flush();

            try{
                $this->mailService->sendDatasetAccessGrantToken($dataset, $userId, $rawToken);
            }catch (\Throwable $e) {
                $this->logger->error('Error granting access and sending notification', ['exception' => $e]);
                throw new \Exception('Error granting access and sending notification: ' . $e->getMessage());
                throw new InternalErrorException();
            }
        }
        else {
            $user = $userRepo->find($userId);
            if(!$user) {
                $this->logger->error('User with ID ' . $userId . ' not found.');
                throw new UserNotFoundException();
            }
            if($dataset->getAccessList() !== null && in_array($user->getId(), $dataset->getAccessList())){
                $this->logger->error('User with ID ' . $userId . ' already has access to dataset ID ' . $datasetId);
                throw new InternalErrorException();
            }
            else{
                try{
                    $dataset->setAccessList(array_merge($dataset->getAccessList() ?? [], [$user->getId()]));
                    $this->em->persist($dataset);
                    $this->em->flush();
                    $this->mailService->sendDatasetAccessGrant($dataset, $user);
                }catch (\Throwable $e) {
                    $this->logger->error('Error granting access and sending notification', ['exception' => $e]);
                    throw new InternalErrorException();
                }
            }
        }
    }

    /**
     * Create access token and update the dataset's access list.
     * 
     * @param Dataset $dataset dataset entity
     * @param string $name token name
     * @return string $token access token
     */
    public function createAccessToken(Dataset $dataset, string $name): string
    {
        $id = $dataset->getId();

        //Verify $name is not already used
        $existingToken = $this->em->getRepository(DatasetTokenAccess::class)->findOneBy([
            'datasetId' => $id,
            'name' => $name,
        ]);
        if ($existingToken) {
            return 'taken'; // Token name already exists for this dataset
        }

        // Create token
        $tokenValue = bin2hex(random_bytes(16));
        $token = new DatasetTokenAccess();
        $token->setDatasetId($id);
        $token->setEmail('@ordar');
        $token->setCreatedAt(new \DateTimeImmutable());
        $token->setToken(hash("sha256",$tokenValue));
        $token->setName($name);
        $this->em->persist($token);
        $this->em->flush();

        $this->mailService->sendDatasetAccessToken($dataset, $tokenValue, $name);

        return $tokenValue;
    }

    /**
     * Check if the provided token grants access to the specified dataset.
     * 
     * @param int $datasetId The ID of the dataset to check access for
     * @param string $token The access token to validate
     * @return bool True if the token is valid and grants access, false otherwise
     */
    public function checkTokenAccess(int $datasetId, string $token): bool
    {
        $validToken = $this->em->getRepository(DatasetTokenAccess::class)->findOneBy(['token' => hash("sha256", $token)]);

        return $validToken instanceof DatasetTokenAccess && $validToken->getDatasetId() === $datasetId;
    }

    /**
     * Parses an array of strings and returns an array of trimmed strings.
     * Remove ; and , and divide into separate strings. Empty strings are ignored.
     * 
     * @param array $keywords Array of strings to parse
     * @return array Array of trimmed strings
     */
    private function parseNamedStrings(array $keywords): array
    {
        $values = [];
        foreach ($keywords as $keyword) {
            $name = trim($keyword);
            if ($name) {
                if (strpos($name, ";") !== false) {
                    $name = str_replace(";", ",", $name);
                }
                foreach (explode(',', $name) as $n) {
                    $n = trim($n);
                    if ($n) {
                        $values[] = $n;
                    }
                }
            }
        }
        return $values;
    }

    /**
     * Count the number of pending reviews for a given user.
     * Admins see all non-draft datasets; reviewers see datasets matching their research field categories
     * 
     * @param string $userId The ID of the user to count pending reviews for
     * @return int The count of pending reviews
     * @throws \RuntimeException If the user is not found
     */
    public function countPendingReviews(string $userId): int
    {
        $user = $this->em->getRepository(User::class)->find($userId);
        if (!$user) {
            throw new UserNotFoundException();
        }

        $isAdmin = in_array('ROLE_ADMIN', $user->getRoles(), true);

        $boolQuery = new BoolQuery();
        $boolQuery->addMustNot(new Term(['version' => 'v0']));

        if (!$isAdmin) {
            $categories = $user->getResearchField();
            if (!$categories) {
                return 0;
            }
            $categoryBool = new BoolQuery();
            foreach ((array) $categories as $cat) {
                $categoryBool->addShould(new Term(['metadata.category' => $cat]));
            }
            $categoryBool->setMinimumShouldMatch(1);
            $boolQuery->addMust($categoryBool);
            $boolQuery->addMustNot(new Term(['metadata.auteur.email' => $user->getEmail()]));
        }

        $query = new Query($boolQuery);
        $query->setSize(self::MAX_ID_COLLECTIONSIZE);
        $query->setSource(false);

        $ids = array_map(
            fn($hit) => $hit->getId(),
            $this->client->getIndex('data')->search($query->toArray())->getResults()
        );

        if (!$ids) {
            return 0;
        }

        return (int) $this->em->getRepository(Dataset::class)->createQueryBuilder('d')
            ->select('COUNT(d.id)')
            ->where('d.id IN (:ids)')->setParameter('ids', $ids)
            ->andWhere('d.reviewed = false')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Rotate an existing dataset access token by deleting the old token and creating a new one.
     * 
     * @param DatasetTokenAccess $token The existing token to rotate
     * @return string The new raw token value (unhashed) for the user to use
     */
    public function rotateToken(DatasetTokenAccess $token): string
    {
        $this->em->remove($token);
        $this->em->flush();

        $newRawValue = bin2hex(random_bytes(32));

        $newToken = new DatasetTokenAccess();
        $newToken->setDatasetId($token->getDatasetId());
        $newToken->setEmail($token->getEmail());
        $newToken->setToken(hash('sha256', $newRawValue));
        $newToken->setName($token->getName());
        $newToken->setCreatedAt(new \DateTimeImmutable());
        $this->em->persist($newToken);
        $this->em->flush();

        return $newRawValue;
    }
}