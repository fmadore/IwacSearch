import { EXACT_MODE_PARAMS, isExactQuery, withoutField } from './queryBuilders';

/**
 * The server-side stopword set every keyword search names. Provisioned as
 * StopwordsSync::SET_NAME by the rebuild and cli/stopwords-sync.php;
 * check-schema-drift.js keeps the two equal.
 */
export const STOPWORD_SET = 'fr_default';

/**
 * How many nearest neighbours the vector leg of a hybrid search contributes.
 *
 * Typesense's own default is not a constant: it grows with the page asked for
 * (`max(page * per_page, 100)`), so past result 100 every page turn added
 * documents to the set, the total climbed as the reader paged, and an export
 * (250 per page) held documents the list never showed. Naming `k` makes every
 * request about one query describe one population.
 */
const SEMANTIC_NEIGHBOURS = 100;

/** Shared population policy. Auxiliary requests change only projection and pagination. */
export function queryPolicy(q: string, queryBy: string, stopwords = true, keywordOnly = false) {
  const query = q.trim() ? q : '*';
  const exact = query !== '*' && isExactQuery(query);
  const fields = exact || keywordOnly ? withoutField(queryBy, 'embedding') : queryBy;
  const hybrid = query !== '*' && fields.split(',').some((f) => f.trim() === 'embedding');
  return {
    q: query,
    query_by: fields,
    ...(hybrid ? { vector_query: `embedding:([], k:${SEMANTIC_NEIGHBOURS})` } : {}),
    ...(stopwords && !exact ? { stopwords: STOPWORD_SET } : {}),
    ...(exact ? EXACT_MODE_PARAMS : {}),
    exclude_fields: 'ocr_text,toc_txt,embedding',
  };
}
