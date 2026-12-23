import { describe, expect, it } from 'vitest';
import tokens from '../../tokens.json';
import {
  entityTypeSingular,
  referenceTypeLabel,
  typeLabel,
  type Locale,
} from '../../src/svelte/lib/i18n';

/**
 * A result card and the record it opens name the type alike. The names are the
 * theme's (config/type-names.json there), published in tokens.json as
 * `typeNames`; a rename there fails here until these labels follow.
 */

type Names = { en: string; fr: string };
const published: Record<string, Names & { inItemSet?: Record<string, Names> }> = tokens.typeNames;

/** Class term → what the index stores for it, and how this module labels that. */
const RECORDS: Record<string, (locale: Locale) => string> = {
  'bibo:Article': (l) => typeLabel('article', l),
  'bibo:Issue': (l) => typeLabel('publication', l),
  'bibo:Document': (l) => typeLabel('document', l),
  'bibo:AudioVisualDocument': (l) => typeLabel('audiovisual', l),
  'bibo:Image': (l) => typeLabel('photograph', l),
  'bibo:AcademicArticle': (l) => referenceTypeLabel('Article de revue', l),
  'bibo:Chapter': (l) => referenceTypeLabel('Chapitre', l),
  'bibo:Thesis': (l) => referenceTypeLabel('Thèse', l),
  'bibo:Book': (l) => referenceTypeLabel('Livre', l),
  'bibo:Report': (l) => referenceTypeLabel('Rapport', l),
  'fabio:BookReview': (l) => referenceTypeLabel('Compte rendu', l),
  'bibo:PersonalCommunication': (l) => referenceTypeLabel('Communication', l),
  'bibo:EditedBook': (l) => referenceTypeLabel('Ouvrage collectif', l),
  'fabio:BlogPost': (l) => referenceTypeLabel('Article de blog', l),
  'foaf:Person': (l) => entityTypeSingular('Personnes', l),
  'dcterms:Location': (l) => entityTypeSingular('Lieux', l),
  'foaf:Organization': (l) => entityTypeSingular('Organisations', l),
  'bibo:Event': (l) => entityTypeSingular('Événements', l),
  'fabio:AuthorityFile': (l) => entityTypeSingular('Sujets', l),
};

describe('record type names', () => {
  it('covers every class the theme names', () => {
    expect(Object.keys(RECORDS).sort()).toEqual(Object.keys(published).sort());
  });

  it.each(Object.keys(RECORDS))('%s reads as on the record page', (term) => {
    const name = published[term];
    expect(name).toBeDefined();
    expect({ en: RECORDS[term]?.('en'), fr: RECORDS[term]?.('fr') }).toEqual({
      en: name?.en,
      fr: name?.fr,
    });
  });

  it('names an authority record apart from a subject', () => {
    const name = published['fabio:AuthorityFile']?.inItemSet?.['267'];
    expect(entityTypeSingular("Notices d'autorité", 'en')).toBe(name?.en);
    expect(entityTypeSingular("Notices d'autorité", 'fr')).toBe(name?.fr);
  });
});
