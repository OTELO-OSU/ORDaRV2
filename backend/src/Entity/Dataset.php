<?php

namespace App\Entity;

use App\Repository\DatasetRepository;
use Doctrine\ORM\Mapping as ORM;
use Doctrine\Common\Collections\Collection;
use Doctrine\Common\Collections\ArrayCollection;
use App\Entity\DatasetViewStat;

#[ORM\Entity(repositoryClass: DatasetRepository::class)]
class Dataset
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(type: 'json', nullable: true)]
    private array $metadata = [];

    #[ORM\ManyToMany(targetEntity: Category::class, inversedBy: 'datasets')]
    #[ORM\JoinTable(name: 'dataset_category')]
    private Collection $categories;

    #[ORM\ManyToMany(targetEntity: User::class)]
    #[ORM\JoinTable(name: 'dataset_user')]
    private Collection $users;

    #[ORM\ManyToMany(targetEntity: User::class)]
    #[ORM\JoinTable(name: 'dataset_contributor')]
    private Collection $contributors;

    #[ORM\OneToOne(targetEntity: DatasetViewStat::class, cascade: ['persist'])]
    #[ORM\JoinColumn(name: 'view_stat_id')]
    private ?DatasetViewStat $viewStat = null;

    #[ORM\Column]
    private \DateTimeImmutable $CreatedAt;

    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $doc = [];

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    #[ORM\Column(type: 'json')]
    private ?array $metadata_vector = [];

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $DOI = null;

    #[ORM\Column(length: 50)]
    private string $version;

    #[ORM\Column]
    private ?bool $reviewed = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $reviewedBy = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $ReviewedAt = null;

    #[ORM\Column(nullable: true)]
    private ?array $accessList = null;

    #[ORM\Column(type: 'json')]
    private array $syncState = [
        'datacite'  => ['status' => 'pending', 'updatedAt' => null, 'error' => null],
        'mail'      => ['status' => 'pending', 'updatedAt' => null, 'error' => null],
        'notify'    => ['status' => 'pending', 'updatedAt' => null, 'error' => null],
        'embedding' => ['status' => 'pending', 'updatedAt' => null, 'error' => null],
    ];

    public function __construct()
    {
        $this->categories = new ArrayCollection();
        $this->users = new ArrayCollection();
        $this->contributors = new ArrayCollection();
    }

    public function __clone()
    {
        $this->categories = new ArrayCollection($this->categories->toArray());
        $this->users = new ArrayCollection($this->users->toArray());
        $this->contributors = new ArrayCollection($this->contributors->toArray());
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getMetadata(): array
    {
        return $this->metadata;
    }

    public function getViewStat(): ?DatasetViewStat
    {
        return $this->viewStat;
    }

    public function setViewStat(?DatasetViewStat $viewStat): static
    {
        $this->viewStat = $viewStat;

        return $this;
    }

    /**
     * Dedicated full-text indexed title for Elasticsearch.
     */
    public function getTitleText(): string
    {
        $title = $this->metadata['title'] ?? '';
        return is_scalar($title) ? (string) $title : '';
    }

    /**
     * Dedicated full-text indexed description for Elasticsearch.
     */
    public function getDescriptionText(): string
    {
        $description = $this->metadata['description'] ?? '';
        return is_scalar($description) ? (string) $description : '';
    }

    /**
     * Dedicated full-text indexed category values for Elasticsearch.
     */
    public function getCategoryText(): array
    {
        return $this->getCategory();
    }

    /**
     * Dedicated full-text indexed subtitle for Elasticsearch.
     */
    public function getSubtitleText(): string
    {
        $subtitle = $this->metadata['subtitle'] ?? '';
        return is_scalar($subtitle) ? (string) $subtitle : '';
    }

    /**
     * Dedicated full-text indexed keywords for Elasticsearch.
     */
    public function getKeywordsText(): array
    {
        return $this->extractScalarList($this->metadata['keywords'] ?? []);
    }

    /**
     * Dedicated full-text indexed methodology keyword/description values.
     */
    public function getMethodologyKeywordsText(): array
    {
        $entries = $this->metadata['methodologyKeywords'] ?? [];
        return $this->extractNamedParts($entries, ['keyword', 'description']);
    }

    /**
     * Dedicated full-text indexed methodology acronym/description values.
     */
    public function getMethodologyAcronymsText(): array
    {
        $entries = $this->metadata['methodologyAcronyms'] ?? [];
        return $this->extractNamedParts($entries, ['acronym', 'description']);
    }

    /**
     * Dedicated full-text indexed sample type for Elasticsearch.
     */
    public function getSampleTypeText(): string
    {
        $sampleType = $this->metadata['sampleType'] ?? '';
        return is_scalar($sampleType) ? (string) $sampleType : '';
    }

    /**
     * Dedicated full-text indexed sampling point names/descriptions.
     */
    public function getSamplingPointsText(): array
    {
        $entries = $this->metadata['samplingPoints'] ?? [];
        return $this->extractNamedParts($entries, ['name', 'description']);
    }

    /**
     * Dedicated geo-point indexed sampling coordinates for Elasticsearch.
     *
     * @return array<int, array{lat: float, lon: float}>
     */
    public function getSamplingPointsGeo(): array
    {
        $entries = $this->metadata['samplingPoints'] ?? [];
        if (!is_array($entries)) {
            return [];
        }

        $points = [];
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }

            $point = $this->normalizeSamplingPointToWgs84($entry);
            if ($point === null) {
                continue;
            }

            $points[] = $point;
        }

        return $points;
    }

    /**
     * Normalize a sampling point to WGS84 geo point.
     *
     * Supports:
        * - WGS84 Greenwich (lat/lon)
        * - ED50 Greenwich (lat/lon)
        * - NTF meridian of Paris (lat/lon)
        * - ED50 UTM <zone>
        * - WGS84 UTM <zone>
        * - NTF Lambert 1
        * - NTF Lambert 2 extend
        * - RGF93 projection Lambert93
     *
     * @return array{lat: float, lon: float}|null
     */
    private function normalizeSamplingPointToWgs84(array $entry): ?array
    {
        $rawLat = $this->toFloat($entry['latitude'] ?? null);
        $rawLon = $this->toFloat($entry['longitude'] ?? null);
        if ($rawLat === null || $rawLon === null) {
            return null;
        }

        $coordinateSystem = strtoupper((string) ($entry['coordinateSystem'] ?? ''));

        if (str_contains($coordinateSystem, 'RGF93') && str_contains($coordinateSystem, 'LAMBERT93')) {
            // In projected payloads, longitude stores easting and latitude stores northing.
            $point = $this->convertLambert93ToWgs84($rawLon, $rawLat);
            return $this->validateWgs84Point($point);
        }

        if (str_contains($coordinateSystem, 'NTF') && str_contains($coordinateSystem, 'LAMBERT 1')) {
            $point = $this->convertNtfLambertToWgs84($rawLon, $rawLat, 'LAMBERT_1');
            return $this->validateWgs84Point($point);
        }

        if (str_contains($coordinateSystem, 'NTF') && str_contains($coordinateSystem, 'LAMBERT 2')) {
            $point = $this->convertNtfLambertToWgs84($rawLon, $rawLat, 'LAMBERT_2_EXTENDED');
            return $this->validateWgs84Point($point);
        }

        if (str_contains($coordinateSystem, 'NTF') && str_contains($coordinateSystem, 'MERIDIAN OF PARIS')) {
            $point = $this->convertNtfParisToWgs84($rawLat, $rawLon);
            return $this->validateWgs84Point($point);
        }

        if (str_contains($coordinateSystem, 'ED50') && str_contains($coordinateSystem, 'GREENWICH')) {
            $point = $this->convertEd50GreenwichToWgs84($rawLat, $rawLon);
            return $this->validateWgs84Point($point);
        }

        // Handle ED50 UTM easting/northing conversion before geo indexing.
        if (str_contains($coordinateSystem, 'ED50') && str_contains($coordinateSystem, 'UTM')) {
            if (!preg_match('/UTM\s*(\d{1,2})/i', $coordinateSystem, $matches)) {
                return null;
            }

            $zone = (int) $matches[1];
            if ($zone < 1 || $zone > 60) {
                return null;
            }

            $isNorthernHemisphere = !str_contains($coordinateSystem, 'SOUTH');

            // In UTM payloads, longitude stores easting and latitude stores northing.
            $point = $this->convertEd50UtmToWgs84($rawLon, $rawLat, $zone, $isNorthernHemisphere);
            return $this->validateWgs84Point($point);
        }

        if (str_contains($coordinateSystem, 'WGS84') && str_contains($coordinateSystem, 'UTM')) {
            if (!preg_match('/UTM\s*(\d{1,2})/i', $coordinateSystem, $matches)) {
                return null;
            }

            $zone = (int) $matches[1];
            if ($zone < 1 || $zone > 60) {
                return null;
            }

            $isNorthernHemisphere = !str_contains($coordinateSystem, 'SOUTH');

            // In UTM payloads, longitude stores easting and latitude stores northing.
            $point = $this->utmToGeodetic($rawLon, $rawLat, $zone, $isNorthernHemisphere, 6378137.0, 1 / 298.257223563);
            return $this->validateWgs84Point($point);
        }

        // Default path: assume values are already WGS84-like lat/lon.
        return $this->validateWgs84Point(['lat' => $rawLat, 'lon' => $rawLon]);
    }

    /**
     * Convert ED50 UTM coordinates to WGS84 lat/lon.
     *
     * @return array{lat: float, lon: float}|null
     */
    private function convertEd50UtmToWgs84(float $easting, float $northing, int $zone, bool $isNorthernHemisphere): ?array
    {
        // UTM sanity bounds.
        if ($easting < 10000.0 || $easting > 1000000.0 || $northing < 0.0 || $northing > 10000000.0) {
            return null;
        }

        // ED50 is based on International 1924 ellipsoid.
        $ed50 = $this->utmToGeodetic($easting, $northing, $zone, $isNorthernHemisphere, 6378388.0, 1 / 297.0);
        if ($ed50 === null) {
            return null;
        }

        // Approximate geocentric translation for Europe: ED50 -> WGS84.
        return $this->transformDatumToWgs84($ed50['lat'], $ed50['lon'], 6378388.0, 1 / 297.0, -87.0, -98.0, -121.0);
    }

    /**
     * Convert ED50 geographic coordinates (Greenwich) to WGS84.
     *
     * @return array{lat: float, lon: float}|null
     */
    private function convertEd50GreenwichToWgs84(float $lat, float $lon): ?array
    {
        if ($lat < -90.0 || $lat > 90.0 || $lon < -180.0 || $lon > 180.0) {
            return null;
        }

        return $this->transformDatumToWgs84($lat, $lon, 6378388.0, 1 / 297.0, -87.0, -98.0, -121.0);
    }

    /**
     * Convert NTF geographic coordinates (Paris meridian) to WGS84.
     *
     * @return array{lat: float, lon: float}|null
     */
    private function convertNtfParisToWgs84(float $latParisDeg, float $lonParisDeg): ?array
    {
        if ($latParisDeg < -90.0 || $latParisDeg > 90.0 || $lonParisDeg < -180.0 || $lonParisDeg > 180.0) {
            return null;
        }

        // Paris prime meridian offset from Greenwich in degrees.
        $lonGreenwichDeg = $lonParisDeg + 2.33722917;

        // NTF (Clarke 1880 IGN) -> WGS84 approximate translation.
        return $this->transformDatumToWgs84($latParisDeg, $lonGreenwichDeg, 6378249.2, 1 / 293.4660212936269, -168.0, -60.0, 320.0);
    }

    /**
     * Convert NTF Lambert projected coordinates to WGS84.
     *
     * @param 'LAMBERT_1'|'LAMBERT_2_EXTENDED' $lambertType
     * @return array{lat: float, lon: float}|null
     */
    private function convertNtfLambertToWgs84(float $easting, float $northing, string $lambertType): ?array
    {
        if ($lambertType === 'LAMBERT_1') {
            $params = [
                'n' => 0.7604059656,
                'c' => 11603796.98,
                'xs' => 600000.0,
                'ys' => 5657616.674,
            ];
        } elseif ($lambertType === 'LAMBERT_2_EXTENDED') {
            $params = [
                'n' => 0.7289686274,
                'c' => 11745793.39,
                'xs' => 600000.0,
                'ys' => 8199695.768,
            ];
        } else {
            return null;
        }

        $ntf = $this->inverseLambertConformalConic(
            $easting,
            $northing,
            $params['n'],
            $params['c'],
            $params['xs'],
            $params['ys'],
            0.0,
            0.08248325676
        );

        if ($ntf === null) {
            return null;
        }

        // In NTF Lambert, longitude is relative to Paris meridian.
        return $this->convertNtfParisToWgs84($ntf['lat'], $ntf['lon']);
    }

    /**
     * Convert RGF93 Lambert93 projected coordinates to WGS84.
     *
     * @return array{lat: float, lon: float}|null
     */
    private function convertLambert93ToWgs84(float $easting, float $northing): ?array
    {
        // RGF93 is aligned with WGS84 at mapping scale for this use case.
        return $this->inverseLambertConformalConic(
            $easting,
            $northing,
            0.7256077650532670,
            11754255.426096,
            700000.0,
            12655612.049876,
            deg2rad(3.0),
            0.081819191042816
        );
    }

    /**
     * Inverse Lambert Conformal Conic projection.
     *
     * @return array{lat: float, lon: float}|null
     */
    private function inverseLambertConformalConic(
        float $easting,
        float $northing,
        float $n,
        float $c,
        float $xs,
        float $ys,
        float $lonOriginRad,
        float $eccentricity
    ): ?array {
        $dx = $easting - $xs;
        $dy = $ys - $northing;
        $r = sqrt($dx * $dx + $dy * $dy);
        if ($r <= 0.0) {
            return null;
        }

        $gamma = atan2($dx, $dy);
        $lonRad = $lonOriginRad + ($gamma / $n);
        $isoLat = -log(abs($r / $c)) / $n;
        $latRad = $this->isometricLatitudeToGeodetic($isoLat, $eccentricity);

        return [
            'lat' => rad2deg($latRad),
            'lon' => rad2deg($lonRad),
        ];
    }

    private function isometricLatitudeToGeodetic(float $isoLat, float $e): float
    {
        $lat = 2.0 * atan(exp($isoLat)) - M_PI / 2.0;
        for ($i = 0; $i < 8; $i++) {
            $sinLat = sin($lat);
            $lat = 2.0 * atan(pow((1.0 + $e * $sinLat) / (1.0 - $e * $sinLat), $e / 2.0) * exp($isoLat)) - M_PI / 2.0;
        }

        return $lat;
    }

    /**
     * Apply a geocentric translation from source datum to WGS84.
     *
     * @return array{lat: float, lon: float}|null
     */
    private function transformDatumToWgs84(
        float $latDeg,
        float $lonDeg,
        float $sourceA,
        float $sourceF,
        float $dx,
        float $dy,
        float $dz
    ): ?array {
        $sourceEcef = $this->geodeticToEcef(deg2rad($latDeg), deg2rad($lonDeg), 0.0, $sourceA, $sourceF);

        return $this->ecefToGeodetic(
            $sourceEcef['x'] + $dx,
            $sourceEcef['y'] + $dy,
            $sourceEcef['z'] + $dz,
            6378137.0,
            1 / 298.257223563
        );
    }

    /**
     * @param array{lat: float, lon: float}|null $point
     * @return array{lat: float, lon: float}|null
     */
    private function validateWgs84Point(?array $point): ?array
    {
        if ($point === null) {
            return null;
        }

        if (
            !isset($point['lat'], $point['lon'])
            || !is_numeric($point['lat'])
            || !is_numeric($point['lon'])
        ) {
            return null;
        }

        $lat = (float) $point['lat'];
        $lon = (float) $point['lon'];
        if ($lat < -90.0 || $lat > 90.0 || $lon < -180.0 || $lon > 180.0) {
            return null;
        }

        return ['lat' => $lat, 'lon' => $lon];
    }

    /**
     * UTM to geodetic conversion for a given ellipsoid.
     *
     * @return array{lat: float, lon: float}|null
     */
    private function utmToGeodetic(float $easting, float $northing, int $zone, bool $isNorthernHemisphere, float $a, float $f): ?array
    {
        $k0 = 0.9996;
        $e2 = $f * (2.0 - $f);
        $ePrime2 = $e2 / (1.0 - $e2);

        $x = $easting - 500000.0;
        $y = $northing;
        if (!$isNorthernHemisphere) {
            $y -= 10000000.0;
        }

        $m = $y / $k0;
        $mu = $m / ($a * (1.0 - $e2 / 4.0 - 3.0 * $e2 * $e2 / 64.0 - 5.0 * $e2 * $e2 * $e2 / 256.0));

        $e1 = (1.0 - sqrt(1.0 - $e2)) / (1.0 + sqrt(1.0 - $e2));

        $j1 = (3.0 * $e1 / 2.0) - (27.0 * $e1 * $e1 * $e1 / 32.0);
        $j2 = (21.0 * $e1 * $e1 / 16.0) - (55.0 * $e1 * $e1 * $e1 * $e1 / 32.0);
        $j3 = 151.0 * $e1 * $e1 * $e1 / 96.0;
        $j4 = 1097.0 * $e1 * $e1 * $e1 * $e1 / 512.0;

        $fp = $mu
            + $j1 * sin(2.0 * $mu)
            + $j2 * sin(4.0 * $mu)
            + $j3 * sin(6.0 * $mu)
            + $j4 * sin(8.0 * $mu);

        $sinFp = sin($fp);
        $cosFp = cos($fp);
        if ($cosFp == 0.0) {
            return null;
        }

        $tanFp = tan($fp);
        $c1 = $ePrime2 * $cosFp * $cosFp;
        $t1 = $tanFp * $tanFp;
        $n1 = $a / sqrt(1.0 - $e2 * $sinFp * $sinFp);
        $r1 = $a * (1.0 - $e2) / pow(1.0 - $e2 * $sinFp * $sinFp, 1.5);
        if ($n1 == 0.0 || $r1 == 0.0) {
            return null;
        }

        $d = $x / ($n1 * $k0);

        $latRad = $fp - ($n1 * $tanFp / $r1) * (
            ($d * $d / 2.0)
            - (5.0 + 3.0 * $t1 + 10.0 * $c1 - 4.0 * $c1 * $c1 - 9.0 * $ePrime2) * pow($d, 4) / 24.0
            + (61.0 + 90.0 * $t1 + 298.0 * $c1 + 45.0 * $t1 * $t1 - 252.0 * $ePrime2 - 3.0 * $c1 * $c1) * pow($d, 6) / 720.0
        );

        $lonOriginDeg = ($zone - 1) * 6 - 180 + 3;
        $lonRad = deg2rad($lonOriginDeg) + (
            $d
            - (1.0 + 2.0 * $t1 + $c1) * pow($d, 3) / 6.0
            + (5.0 - 2.0 * $c1 + 28.0 * $t1 - 3.0 * $c1 * $c1 + 8.0 * $ePrime2 + 24.0 * $t1 * $t1) * pow($d, 5) / 120.0
        ) / $cosFp;

        return [
            'lat' => rad2deg($latRad),
            'lon' => rad2deg($lonRad),
        ];
    }

    /**
     * @return array{x: float, y: float, z: float}
     */
    private function geodeticToEcef(float $latRad, float $lonRad, float $height, float $a, float $f): array
    {
        $e2 = $f * (2.0 - $f);
        $sinLat = sin($latRad);
        $cosLat = cos($latRad);
        $cosLon = cos($lonRad);
        $sinLon = sin($lonRad);

        $n = $a / sqrt(1.0 - $e2 * $sinLat * $sinLat);

        return [
            'x' => ($n + $height) * $cosLat * $cosLon,
            'y' => ($n + $height) * $cosLat * $sinLon,
            'z' => ($n * (1.0 - $e2) + $height) * $sinLat,
        ];
    }

    /**
     * @return array{lat: float, lon: float}|null
     */
    private function ecefToGeodetic(float $x, float $y, float $z, float $a, float $f): ?array
    {
        $e2 = $f * (2.0 - $f);
        $lon = atan2($y, $x);
        $p = sqrt($x * $x + $y * $y);
        if ($p == 0.0) {
            return null;
        }

        $lat = atan2($z, $p * (1.0 - $e2));
        for ($i = 0; $i < 8; $i++) {
            $sinLat = sin($lat);
            $n = $a / sqrt(1.0 - $e2 * $sinLat * $sinLat);
            $lat = atan2($z + $e2 * $n * $sinLat, $p);
        }

        return [
            'lat' => rad2deg($lat),
            'lon' => rad2deg($lon),
        ];
    }

    private function toFloat(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }

        if (!is_string($value)) {
            return null;
        }

        $normalized = trim(str_replace(',', '.', $value));
        if ($normalized === '' || !is_numeric($normalized)) {
            return null;
        }

        return (float) $normalized;
    }

    /**
     * Dedicated full-text indexed additional field names.
     */
    public function getAdditionalFieldsText(): array
    {
        $entries = $this->metadata['additionalFields'] ?? [];
        return $this->extractNamedParts($entries, ['name']);
    }

    /**
     * Extract scalar string values from a list.
     */
    private function extractScalarList(mixed $list): array
    {
        if (!is_array($list)) {
            return [];
        }

        $out = [];
        foreach ($list as $value) {
            if (is_scalar($value) && $value !== '') {
                $out[] = (string) $value;
            }
        }

        return $out;
    }

    /**
     * Extract configured keys from an array of associative arrays.
     */
    private function extractNamedParts(mixed $entries, array $keys): array
    {
        if (!is_array($entries)) {
            return [];
        }

        $out = [];
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            foreach ($keys as $key) {
                $value = $entry[$key] ?? null;
                if (is_scalar($value) && $value !== '') {
                    $out[] = (string) $value;
                }
            }
        }

        return $out;
    }

    public function setMetadata(array $metadata): static
    {
        $this->metadata = $metadata;
        return $this;
    }

    /**
     * @return Collection<int, Category>
     */
    public function getCategories(): Collection
    {
        return $this->categories;
    }

    /**
     * Convenience getter for Elasticsearch indexing.
     * Returns category names as an array for the "category" field.
     */
    public function getCategory(): array
    {
        return array_map(static fn(Category $category) => $category->getName(), $this->categories->toArray());
    }

    public function addCategory(Category $category): static
    {
        if (!$this->categories->contains($category)) {
            $this->categories->add($category);
        }

        return $this;
    }

    public function removeCategory(Category $category): static
    {
        $this->categories->removeElement($category);

        return $this;
    }

    /**
     * @return Collection<int, User>
     */
    public function getUsers(): Collection
    {
        return $this->users;
    }

    public function addUser(User $user): static
    {
        if (!$this->users->contains($user)) {
            $this->users->add($user);
        }

        return $this;
    }

    public function removeUser(User $user): static
    {
        $this->users->removeElement($user);

        return $this;
    }

    /** @return Collection<int, User> */
    public function getContributors(): Collection
    {
        return $this->contributors;
    }

    public function addContributor(User $user): static
    {
        if (!$this->contributors->contains($user)) {
            $this->contributors->add($user);
        }

        return $this;
    }

    public function removeContributor(User $user): static
    {
        $this->contributors->removeElement($user);

        return $this;
    }

    public function getCreatedAt(): ?\DateTimeImmutable
    {
        return $this->CreatedAt;
    }

    public function setCreatedAt(\DateTimeImmutable $CreatedAt): static
    {
        $this->CreatedAt = $CreatedAt;

        return $this;
    }

    public function getUpdatedAt(): ?\DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function setUpdatedAt(?\DateTimeImmutable $updatedAt): static
    {
        $this->updatedAt = $updatedAt;

        return $this;
    }

    public function getDoc(): ?array
    {
        return $this->doc;
    }

    public function setDoc(?array $doc): static
    {
        $this->doc = $doc;

        return $this;
    }

    public function addDocFile(string $originalName, string $savedName): static
    {
        $current = $this->doc ?? [];
        $doi = (string) ($this->getDoi() ?? '');
        $docSubDir = $doi;
        if ($doi !== '' && str_starts_with(strtoupper($doi), 'DRAFT-')) {
            $docSubDir = 'DRAFT/' . substr($doi, strlen('DRAFT-'));
        }
        $current[] = [
            'original' => $originalName,
            'saved' => $savedName,
            'url' => rtrim($_ENV['UPLOAD_DIR'], '/') . '/' . $docSubDir . '/' . $savedName
        ];
        $this->doc = $current;

        return $this;
    }


    public function getMetadataVector(): array
    {
        return $this->metadata_vector;
    }

    public function setMetadataVector(array $metadata_vector): static
    {
        $this->metadata_vector = $metadata_vector;

        return $this;
    }

    public function getDOI(): ?string
    {
        return $this->DOI;
    }

    public function setDOI(?string $DOI): static
    {
        $this->DOI = $DOI;

        return $this;
    }

    public function getVersion(): ?string
    {
        return $this->version;
    }

    public function setVersion(?string $version): static
    {
        $this->version = $version;

        return $this;
    }

    public function resetId(): void
    {
        $this->id = null;
    }

    public function isReviewed(): ?bool
    {
        return $this->reviewed;
    }

    public function setReviewed(bool $reviewed): static
    {
        $this->reviewed = $reviewed;

        return $this;
    }

    public function getReviewedBy(): ?string
    {
        return $this->reviewedBy;
    }

    public function setReviewedBy(?string $reviewedBy): static
    {
        $this->reviewedBy = $reviewedBy;

        return $this;
    }

    public function getReviewedAt(): ?\DateTimeImmutable
    {
        return $this->ReviewedAt;
    }

    public function setReviewedAt(?\DateTimeImmutable $ReviewedAt): static
    {
        $this->ReviewedAt = $ReviewedAt;

        return $this;
    }

    public function getAccessList(): ?array
    {
        return $this->accessList;
    }

    public function setAccessList(?array $accessList): static
    {
        $this->accessList = $accessList;

        return $this;
    }

    public function getSyncState(): array
    {
        return $this->syncState;
    }

    public function setSyncState(array $syncState): static
    {
        $this->syncState = $syncState;

        return $this;
    }

    public function resetSyncState(): static
    {
        $this->syncState = [
            'datacite'  => ['status' => 'pending', 'updatedAt' => null, 'error' => null],
            'mail'      => ['status' => 'pending', 'updatedAt' => null, 'error' => null],
            'notify'    => ['status' => 'pending', 'updatedAt' => null, 'error' => null],
            'embedding' => ['status' => 'pending', 'updatedAt' => null, 'error' => null],
        ];

        return $this;
    }


}