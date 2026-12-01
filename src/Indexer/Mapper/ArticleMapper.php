<?php

declare(strict_types=1);

namespace IwacSearch\Indexer\Mapper;

use IwacSearch\IwacInstance;
use IwacSearch\Indexer\PropertyValues;

/**
 * Articles (bibo:Article, class 36) — digitised newspaper articles.
 *
 * Richest subset: full OCR, every model's AI sentiment, original-source URL,
 * AI summary. (LDA topic labels were HF-only and are intentionally dropped.)
 */
final class ArticleMapper extends AbstractMapper
{
    public function subsetName(): string
    {
        return 'articles';
    }

    public function classIds(): array
    {
        return [IwacInstance::CLASS_ARTICLE];
    }

    protected function typeTag(): string
    {
        return 'article';
    }

    public function readTerms(): array
    {
        return array_values(array_unique(array_merge(
            self::COMMON_TERMS,
            self::BODY_TERMS,
            self::DESCRIPTION_TERMS,
            self::sentimentTerms(),
        )));
    }

    public function map(array $item, PropertyValues $values, ?string $thumbnailUrl): array
    {
        $values = $values->publicMetadata();
        $doc = $this->buildBase($item, $values, $thumbnailUrl);

        $this->maybeAdd($doc, 'source_url', $values->firstScalar('fabio:hasURL'));
        $this->addCommonFacets($doc, $values, press: true);
        $this->addAuthorityEntities($doc, $values);
        $this->addDateFields($doc, $values);
        $this->addBodyFields($doc, $values);
        $this->addDescription($doc, $values);
        $this->addAiSentiment($doc, $values);

        return $doc;
    }
}
