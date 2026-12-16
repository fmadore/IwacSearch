<?php

declare(strict_types=1);

namespace IwacSearch\Indexer;

use IwacSearch\IwacInstance;

/**
 * In-memory authority lookup built directly from the Omeka entity classes —
 * the MySQL-native replacement for the HF-`index`-driven AuthorityResolver.
 *
 * Two jobs, one cache:
 *
 *   1. CONTENT resolution. Content items link entities via `dcterms:subject`
 *      and `dcterms:spatial` as value_resource links. resolve() takes those
 *      target ids and buckets them by the TARGET's resource class — so a
 *      subject pointing at a foaf:Person (94) lands in persons_ss, a
 *      bibo:Event (54) in events_ss, etc. This is strictly more accurate than
 *      the old HF path, which matched on the Titre string and silently
 *      dropped anything it couldn't resolve.
 *
 *   2. ENTITY collection source. entities() yields one record per authority
 *      item for IndexReindexer to turn into the browsable `iwac_index`
 *      collection. The occurrence metrics (frequency / first–last year /
 *      countries) are NOT here — they're accumulated during the content pass
 *      and merged in by the reindexer.
 *
 * Class → bucket / type map (from the iwac-data structure reference):
 *   94  foaf:Person        → persons_ss        / "Personnes"
 *   96  foaf:Organization  → organisations_ss  / "Organisations"
 *   9   dcterms:Location   → places_ss         / "Lieux"
 *   54  bibo:Event         → events_ss         / "Événements"
 *   244 fabio:AuthorityFile→ topics_ss         / "Sujets"  (in item-set 1)
 *                          → (no content bucket)/ "Notices d'autorité" (set 267)
 *
 * "Notices d'autorité" entities are browsable in the entity collection but are
 * NOT resolved into content facets (bucket = null), matching the old HF
 * behaviour where only Sujets fed topics_ss.
 *
 * @phpstan-type ContentBucket 'persons_ss'|'organisations_ss'|'places_ss'|'events_ss'|'topics_ss'
 * @phpstan-type AuthorityEntity array{
 *   id:int, type:string, title:string, aliases:list<string>, description:string,
 *   coordinates:string, identifier:string, wikidata_id:string, orcid:string, openalex_id:string,
 *   is_part_of:list<string>, thumbnail:?string, is_public:bool
 * }
 */
final class EntityAuthority
{
    /** @var list<int> The entity classes this authority is built from. */
    public const CLASS_IDS = IwacInstance::ENTITY_CLASSES;

    /** Property terms the build needs beyond the resource.title column. */
    public const READ_TERMS = [
        'dcterms:alternative',
        'dcterms:description',
        'curation:coordinates',
        'dcterms:identifier',
        // Entity category — for organisations this holds the organisation
        // kind ("Organisation islamique", …). Linked or literal.
        'dcterms:isPartOf',
    ];

    private const AUTHORITY_FILE_CLASS = IwacInstance::CLASS_AUTHORITY_FILE;
    private const SET_NOTICES = IwacInstance::SET_NOTICES_AUTORITE;

    /** @var array<int, array{
     *   class:int, type:string, bucket:ContentBucket|null, title:string, aliases:list<string>,
     *   description:string, coordinates:string, identifier:string, wikidata_id:string, orcid:string, openalex_id:string,
     *   is_part_of:list<string>, thumbnail:?string, is_public:bool
     * }> */
    private array $byId = [];

    private bool $built = false;

    /** @var array<int, true> Includes absent and non-authority IDs. */
    private array $loaded = [];

    public function invalidate(): void
    {
        $this->byId = [];
        $this->loaded = [];
        $this->built = false;
    }

    /**
     * Populate the cache by streaming the entity classes from MySQL.
     *
     * Idempotent: clears prior state first. The 244 Sujets-vs-Notices split
     * needs item-set membership, so it's resolved in a second batched pass
     * over the authority-file ids only.
     */
    public function build(OmekaSourceReader $reader): self
    {
        $this->invalidate();

        foreach ($reader->streamDocs(self::CLASS_IDS, self::READ_TERMS, null, true) as $doc) {
            $this->addRecord($doc['item'], $doc['values'], $doc['thumbnail']);
        }

        $this->built = true;
        return $this;
    }

    /**
     * Load specific entity ids on demand and cache them — the incremental
     * path, where rebuilding the whole authority per item save would be far
     * too expensive. Only ids that are actually authority items (one of
     * CLASS_IDS) are recorded; anything else is ignored.
     *
     * @param list<int> $ids
     */
    public function ensureLoaded(OmekaSourceReader $reader, array $ids): void
    {
        $missing = array_values(array_filter(
            array_unique($ids),
            fn(int $id): bool => !isset($this->loaded[$id]),
        ));
        if ($missing !== []) {
            foreach ($missing as $id) {
                $this->loaded[$id] = true;
            }
            foreach ($reader->loadResources($missing, self::READ_TERMS) as $doc) {
                if (in_array($doc['item']['class'], self::CLASS_IDS, true)) {
                    $this->addRecord($doc['item'], $doc['values'], $doc['thumbnail']);
                }
            }
        }
        $this->built = true;
    }

    /**
     * Record one authority item into the cache.
     *
     * @param array{id:int,title:string,is_public:bool,class:int,template:?int,item_sets:list<int>} $item
     */
    private function addRecord(array $item, PropertyValues $values, ?string $thumbnail): void
    {
        $values = $values->publicMetadata();
        $this->loaded[$item['id']] = true;
        [$type, $bucket] = $this->classDefault($item['class']);
        // Refine authority files (class 244): an item in the Notices d'autorité
        // set (267) is browsable as its own type but is NEVER a content facet;
        // everything else on 244 is a subject heading (classDefault already
        // mapped it to Sujets/topics_ss).
        if (
            $item['class'] === self::AUTHORITY_FILE_CLASS
            && in_array(self::SET_NOTICES, $item['item_sets'], true)
        ) {
            $type = "Notices d'autorité";
            $bucket = null;
        }

        $iwacKey = $values->firstScalarMatching('dcterms:identifier', IwacInstance::IDENTIFIER_PATTERN);
        $this->byId[$item['id']] = [
            'class'       => $item['class'],
            'type'        => $type,
            'bucket'      => $bucket,
            'title'       => $item['title'],
            'aliases'     => $values->literals('dcterms:alternative'),
            'description' => $values->firstLiteral('dcterms:description'),
            'coordinates' => $values->firstLiteral('curation:coordinates'),
            // The IWAC record key, not whichever identifier comes first: an
            // authority often lists its Wikidata / ORCID label before it.
            'identifier'  => $iwacKey !== '' ? $iwacKey : $values->firstLiteral('dcterms:identifier'),
            // The Wikidata entity the authority is reconciled with — a URI
            // on dcterms:identifier, read by its address, not its label.
            'wikidata_id' => ExternalIds::wikidataQid($values->uris('dcterms:identifier')),
            // A researcher's ORCID iD and OpenAlex author, on the same
            // property and read the same way.
            'orcid'       => ExternalIds::orcid($values->uris('dcterms:identifier')),
            'openalex_id' => ExternalIds::openalexId($values->uris('dcterms:identifier')),
            // Linked-resource title OR literal — isPartOf is catalogued both
            // ways in the IWAC index.
            'is_part_of'  => $values->displays('dcterms:isPartOf'),
            'thumbnail'   => $thumbnail,
            'is_public'   => $item['is_public'],
        ];
    }

    /**
     * Resolve a list of linked-resource ids (the value_resource_id of every
     * dcterms:subject / dcterms:spatial value on a content item) into the
     * per-bucket entity facets, the flat id list, and the alias FTS field.
     *
     * @param  list<int> $linkedIds
     * @return array{
     *   persons_ss?:list<string>, organisations_ss?:list<string>,
     *   places_ss?:list<string>, events_ss?:list<string>, topics_ss?:list<string>,
     *   entity_ids?:list<int>, entity_aliases_txt?:list<string>
     * }
     */
    public function resolve(array $linkedIds): array
    {
        if ($linkedIds === []) {
            return [];
        }
        if (!$this->built) {
            throw new \LogicException('EntityAuthority::resolve called before build() or ensureLoaded()');
        }

        $buckets = [];
        $entityIds = [];
        $aliases = [];

        foreach ($linkedIds as $id) {
            $e = $this->byId[$id] ?? null;
            if ($e === null || !$e['is_public'] || $e['bucket'] === null) {
                continue; // unknown target, or a "Notices d'autorité" (not a facet)
            }
            // An authority with no public title still counts as linked (ids,
            // aliases), but an empty string is no facet value.
            if (trim($e['title']) !== '') {
                $buckets[$e['bucket']][] = $e['title'];
            }
            $entityIds[] = $id;
            foreach ($e['aliases'] as $alias) {
                $aliases[] = $alias;
            }
        }

        $out = [];
        foreach ($buckets as $field => $vals) {
            $out[$field] = array_values(array_unique($vals));
        }
        if ($entityIds !== []) {
            $out['entity_ids'] = array_values(array_unique($entityIds));
        }
        if ($aliases !== []) {
            $out['entity_aliases_txt'] = array_values(array_unique($aliases));
        }
        return $out;
    }

    /**
     * Resolve linked NON-SUBJECT role targets — authorship (dcterms:creator;
     * bibo:authorList / bibo:editorList on references) and the publisher — to
     * the flat id lists behind `author_entity_ids` / `publisher_entity_ids`.
     *
     * Deliberately NOT part of resolve(): a byline is not a subject heading.
     * These must never reach the persons_ss / topics_ss FACETS, which answer
     * "who is this document ABOUT" — folding writers in there would make every
     * prolific journalist a top subject of the archive. They do, however,
     * count toward the entity's `frequency`, which is a document count across
     * all roles (see EntityOccurrences). Separate facets, one occurrence
     * figure.
     *
     * Unlike resolve(), a null bucket is NOT a reason to skip: "Notices
     * d'autorité" records are absent from the content facets but are still
     * rows in the entity collection, so an authored count on them displays
     * fine. The only filter is that the target IS a known authority record.
     *
     * @param  list<int> $linkedIds
     * @return list<int>
     */
    public function resolveAuthorIds(array $linkedIds): array
    {
        if ($linkedIds === [] || !$this->built) {
            return [];
        }
        $out = [];
        foreach ($linkedIds as $id) {
            if (($this->byId[$id]['is_public'] ?? false) === true) {
                $out[$id] = true;
            }
        }
        return array_keys($out);
    }

    /**
     * Yield every authority record for the entity collection build.
     *
     * @return iterable<int, AuthorityEntity>
     */
    public function entities(): iterable
    {
        foreach ($this->byId as $id => $e) {
            yield [
                'id'          => $id,
                'type'        => $e['type'],
                'title'       => $e['title'],
                'aliases'     => $e['aliases'],
                'description' => $e['description'],
                'coordinates' => $e['coordinates'],
                'identifier'  => $e['identifier'],
                'wikidata_id' => $e['wikidata_id'],
                'orcid'       => $e['orcid'],
                'openalex_id' => $e['openalex_id'],
                'is_part_of'  => $e['is_part_of'],
                'thumbnail'   => $e['thumbnail'],
                'is_public'   => $e['is_public'],
            ];
        }
    }

    public function size(): int
    {
        return count($this->byId);
    }

    /** @return array{0:string,1:ContentBucket|null} [type label, content bucket] for a class. */
    private function classDefault(int $class): array
    {
        return match ($class) {
            IwacInstance::CLASS_PERSON       => ['Personnes', 'persons_ss'],
            IwacInstance::CLASS_ORGANISATION => ['Organisations', 'organisations_ss'],
            IwacInstance::CLASS_PLACE        => ['Lieux', 'places_ss'],
            IwacInstance::CLASS_EVENT        => ['Événements', 'events_ss'],
            // Authority files are refined by item-set after the stream;
            // default to Sujets.
            IwacInstance::CLASS_AUTHORITY_FILE => ['Sujets', 'topics_ss'],
            default => ['', null],
        };
    }
}
