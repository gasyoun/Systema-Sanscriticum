#!/usr/bin/env python3
"""Proof for the H4783 gate: the current baseline passes, mismatched snapshots fail.

Each mismatch is built on a temporary copy of the real vendored snapshots. The
compatibility mismatches also RE-HASH their manifest, the way a real vendor refresh
ships a self-consistent manifest, so a green pin-integrity layer cannot be what
catches them.

    python -m unittest scripts/test_check_vendored_corpus_compat.py -v
"""
import contextlib
import hashlib
import io
import json
import os
import shutil
import sys
import tempfile
import unittest

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import check_vendored_corpus_compat as gate  # noqa: E402

REPO = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
SNAPSHOT_DIRS = gate.FREEZE_DIRS + [gate.GRAMMAR_LAB_DIR]


def write_json(path, doc):
    with open(path, 'w', encoding='utf-8', newline='\n') as fh:
        json.dump(doc, fh, ensure_ascii=False, indent=2)
        fh.write('\n')


def read_json(path):
    with open(path, encoding='utf-8') as fh:
        return json.load(fh)


class GateTest(unittest.TestCase):
    def setUp(self):
        self.root = tempfile.mkdtemp(prefix='h4783-')
        for name in SNAPSHOT_DIRS:
            shutil.copytree(os.path.join(REPO, 'resources', 'data', name),
                            os.path.join(self.root, 'resources', 'data', name))

    def tearDown(self):
        shutil.rmtree(self.root, ignore_errors=True)

    def path(self, name, filename):
        return os.path.join(self.root, 'resources', 'data', name, filename)

    def run_gate(self):
        with contextlib.redirect_stdout(io.StringIO()):
            return gate.run(self.root)

    def rehash(self, name, filename):
        """Make the snapshot's manifest agree with the edited file, like a vendor refresh."""
        with open(self.path(name, filename), 'rb') as fh:
            payload = fh.read()
        digest = hashlib.sha256(payload).hexdigest()
        if name == gate.GRAMMAR_LAB_DIR:
            manifest_path = self.path(name, 'manifest.json')
            manifest = read_json(manifest_path)
            for feed in manifest['feeds']:
                if os.path.basename(feed['path']) == filename:
                    feed['sha256'] = digest
        else:
            manifest_path = self.path(name, 'MANIFEST.json')
            manifest = read_json(manifest_path)
            for pack in manifest['packs']:
                if os.path.basename(pack['pin_path']) == filename:
                    pack['sha256'] = digest
                    pack['bytes'] = len(payload)
        write_json(manifest_path, manifest)

    def assertFailsWith(self, needle):
        report = self.run_gate()
        self.assertTrue(report.failures, 'mismatched snapshot passed the gate')
        self.assertTrue(any(needle in line for line in report.failures),
                        'expected a failure mentioning %r, got %r' % (needle, report.failures))

    # -- baseline --------------------------------------------------------------

    def test_current_baseline_passes(self):
        report = self.run_gate()
        self.assertEqual([], report.failures)

    def test_real_checkout_passes(self):
        with contextlib.redirect_stdout(io.StringIO()):
            self.assertEqual([], gate.run(REPO).failures)

    # -- taxonomy mismatches (re-hashed, so only compatibility can catch them) --

    def test_dropped_topic_breaks_frozen_evaluation(self):
        bundle_path = self.path('grammar_lab', 'grammar_lab.json')
        bundle = read_json(bundle_path)
        queries = read_json(self.path('grammar_lab', 'frozen_queries.json'))
        target = queries['queries'][0]['acceptable_topic_ids'][0]
        bundle['topics'] = [t for t in bundle['topics'] if t['id'] != target]
        bundle['exercises'] = [e for e in bundle['exercises'] if e['topic_id'] != target]
        write_json(bundle_path, bundle)
        self.rehash('grammar_lab', 'grammar_lab.json')
        self.assertFailsWith('frozen_queries.json')

    def test_renamed_topic_breaks_vectors_and_queries(self):
        bundle_path = self.path('grammar_lab', 'grammar_lab.json')
        bundle = read_json(bundle_path)
        old = bundle['topics'][0]['id']
        bundle['topics'][0]['id'] = old + '-v2'
        for exercise in bundle['exercises']:
            if exercise['topic_id'] == old:
                exercise['topic_id'] = old + '-v2'
        write_json(bundle_path, bundle)
        self.rehash('grammar_lab', 'grammar_lab.json')
        self.assertFailsWith('topic_vectors.json: vector ids do not match topic ids')

    def test_unpublished_topic_breaks_frozen_evaluation(self):
        bundle_path = self.path('grammar_lab', 'grammar_lab.json')
        bundle = read_json(bundle_path)
        bundle['topics'][0]['status'] = 'needs_review'
        write_json(bundle_path, bundle)
        self.rehash('grammar_lab', 'grammar_lab.json')
        self.assertFailsWith('not published by the bundle')

    def test_schema_major_bump_fails(self):
        queries_path = self.path('grammar_lab', 'frozen_queries.json')
        queries = read_json(queries_path)
        queries['schema_version'] = '2.0.0'
        write_json(queries_path, queries)
        self.rehash('grammar_lab', 'frozen_queries.json')
        self.assertFailsWith('off the pinned major')

    def test_vector_dimensionality_change_fails(self):
        vectors_path = self.path('grammar_lab', 'topic_vectors.json')
        vectors = read_json(vectors_path)
        vectors['vectors'][0]['vector'] = vectors['vectors'][0]['vector'][:-1]
        write_json(vectors_path, vectors)
        self.rehash('grammar_lab', 'topic_vectors.json')
        self.assertFailsWith('not of dimensionality')

    # -- corpus mismatches ----------------------------------------------------

    def test_reshaped_token_fails(self):
        pack_path = self.path('nala_subhashita', 'nala-2.json')
        pack = read_json(pack_path)
        token = pack['sentences'][0]['tokens'][0]
        token['headword'] = token.pop('lemma')
        write_json(pack_path, pack)
        self.rehash('nala_subhashita', 'nala-2.json')
        self.assertFailsWith('lacks lemma')

    def test_stats_disagreeing_with_sentences_fails(self):
        pack_path = self.path('cohort_start_chteniya', 'hitopadesa-0.json')
        pack = read_json(pack_path)
        pack['sentences'] = pack['sentences'][:-1]
        write_json(pack_path, pack)
        self.rehash('cohort_start_chteniya', 'hitopadesa-0.json')
        self.assertFailsWith('stats.sentences says')

    def test_broken_subhashita_shape_fails(self):
        pack_path = self.path('nala_subhashita', 'subhashita_beginner_pack.json')
        pack = read_json(pack_path)
        pack['sayings'][0]['lines'] = [{'text': 'flat'}]
        write_json(pack_path, pack)
        self.rehash('nala_subhashita', 'subhashita_beginner_pack.json')
        self.assertFailsWith('lacks lines[].chunks[]')

    def test_malformed_topic_row_is_a_fail_line_not_a_crash(self):
        # Found by the independent verifier: a topic without `id` used to raise KeyError
        # and drop the FAIL lines already gathered (here: the corpus pin mismatch below).
        with open(self.path('nala_subhashita', 'nala-1.json'), 'ab') as fh:
            fh.write(b' ')
        bundle_path = self.path('grammar_lab', 'grammar_lab.json')
        bundle = read_json(bundle_path)
        del bundle['topics'][0]['id']
        write_json(bundle_path, bundle)
        self.rehash('grammar_lab', 'grammar_lab.json')
        report = self.run_gate()
        self.assertTrue(any('malformed snapshot' in line for line in report.failures))
        self.assertTrue(any('nala-1.json: manifest says sha256' in line for line in report.failures))

    # -- pin-integrity mismatches (manifest NOT updated) ----------------------

    def test_hand_edited_corpus_bytes_fail(self):
        with open(self.path('nala_subhashita', 'nala-1.json'), 'ab') as fh:
            fh.write(b' ')
        self.assertFailsWith('nala_subhashita/nala-1.json: manifest says sha256')

    def test_unmanifested_file_fails(self):
        with open(self.path('cohort_start_chteniya', 'extra.json'), 'w', encoding='utf-8') as fh:
            fh.write('{}\n')
        self.assertFailsWith('not listed in the snapshot manifest')

    def test_known_defect_does_not_mask_further_drift(self):
        vectors_path = self.path('grammar_lab', 'topic_vectors.json')
        vectors = read_json(vectors_path)
        vectors['revision'] = 'tampered'
        write_json(vectors_path, vectors)
        self.assertFailsWith('matches neither the manifest nor the recorded known-defect bytes')


class SyntheticReadingPackShapeTest(unittest.TestCase):
    """Use only fake packs, with valid manifest bytes and SHA to isolate compatibility."""

    def check_tokens(self, tokens, token_count=None):
        pack = {
            'title': 'Synthetic', 'ref': 'test', 'text_name': 'test', 'source': 'fixture',
            'stats': {'sentences': 1, 'tokens': len(tokens) if token_count is None else token_count,
                      'linked_tokens': 0, 'link_rate_pct': 0},
            'sentences': [{'locus': '1', 'text': 'धर्मः', 'tokens': tokens}],
        }
        with tempfile.TemporaryDirectory(prefix='reading-pack-shape-') as data_dir:
            name = 'synthetic_pack'
            directory = os.path.join(data_dir, name)
            os.makedirs(directory)
            filename = 'sample.json'
            path = os.path.join(directory, filename)
            write_json(path, pack)
            digest, size = gate.sha256_of(path)
            write_json(os.path.join(directory, 'MANIFEST.json'), {'packs': [{
                'pin_path': filename, 'sha256': digest, 'bytes': size, 'kind': 'reading_pack',
            }]})
            report = gate.Report()
            self.assertEqual(1, gate.check_freeze_dir(data_dir, name, report))
        return report.failures

    def test_string_token_with_required_field_names_is_not_an_object(self):
        failures = self.check_tokens(['form lemma'])
        self.assertTrue(any('token 0 must be an object' in line for line in failures), failures)

    def test_object_tokens_container_is_not_a_list(self):
        failures = self.check_tokens({'form lemma': {'form': 'धर्मः', 'lemma': None}})
        self.assertTrue(any('tokens must be a list' in line for line in failures), failures)

    def test_list_token_with_required_field_names_is_not_an_object(self):
        failures = self.check_tokens([['form', 'lemma']])
        self.assertTrue(any('token 0 must be an object' in line for line in failures), failures)

    def test_missing_lemma_and_wrong_stats_still_fail(self):
        failures = self.check_tokens([{'form': 'धर्मः'}])
        self.assertTrue(any('lacks lemma' in line for line in failures), failures)
        failures = self.check_tokens([{'form': 'धर्मः', 'lemma': None}], token_count=2)
        self.assertTrue(any('stats.tokens says' in line for line in failures), failures)

    def test_valid_list_and_nullable_lemma_and_empty_tokens_remain_accepted(self):
        self.assertEqual([], self.check_tokens([{'form': 'धर्मः', 'lemma': None},
                                                 {'form': 'योगः', 'lemma': 'yoga'}]))
        self.assertEqual([], self.check_tokens([]))


class SyntheticSubhashitaChunkShapeTest(unittest.TestCase):
    """Manifest hashes are valid; only the adapter's input shape is varied."""

    def check_chunks(self, chunks):
        return self.check_pack({'slug': 'synthetic', 'title': 'Synthetic', 'sayings': [
            {'num': 1, 'iast': 'dharmaḥ', 'lines': [{'chunks': chunks}]},
        ]})

    def check_pack(self, pack):
        with tempfile.TemporaryDirectory(prefix='subhashita-chunk-shape-') as data_dir:
            name = 'synthetic_subhashita'
            directory = os.path.join(data_dir, name)
            os.makedirs(directory)
            filename = 'sample.json'
            path = os.path.join(directory, filename)
            write_json(path, pack)
            digest, size = gate.sha256_of(path)
            write_json(os.path.join(directory, 'MANIFEST.json'), {'packs': [{
                'pin_path': filename, 'sha256': digest, 'bytes': size, 'kind': 'subhashita_reader_pack',
            }]})
            report = gate.Report()
            self.assertEqual(1, gate.check_freeze_dir(data_dir, name, report))
        return report.failures

    def test_sayings_and_lines_keep_the_documented_array_shape(self):
        for sayings, expected in (
            ({'0': {'lines': []}}, 'sayings must be a list'),
            (['dharmaḥ'], 'saying 0 must be an object'),
            ([{'lines': ['dharmaḥ']}], 'lacks lines[].chunks[]'),
            ([{'lines': [{'text': 'flat'}]}], 'lacks lines[].chunks[]'),
        ):
            with self.subTest(sayings=sayings):
                failures = self.check_pack({'slug': 'synthetic', 'title': 'Synthetic', 'sayings': sayings})
                self.assertTrue(any(expected in line for line in failures), failures)

    def test_chunk_and_form_container_types_are_checked(self):
        for chunk in ('dharmaḥ', {'t': 'dharmaḥ'}, {'t': {'0': 'dharmaḥ'}}, {}):
            with self.subTest(chunk=chunk):
                self.assertTrue(self.check_chunks([chunk]))

    def test_invalid_form_cannot_be_string_cast_into_a_reader_token(self):
        failures = self.check_chunks([{'t': [['dharmaḥ']]}])
        self.assertTrue(any('form 0 must be a string' in line for line in failures), failures)

    def test_optional_lemma_and_gloss_containers_cannot_be_scalar(self):
        for name in ('lemma_slp1', 'gloss_ru'):
            with self.subTest(name=name):
                failures = self.check_chunks([{'t': ['dharmaḥ'], name: 'dharma'}])
                self.assertTrue(any(name + ' must be a list' in line for line in failures), failures)

    def test_rendered_gloss_values_cannot_be_nonstring(self):
        for name in ('surface', 'lemma'):
            with self.subTest(name=name):
                failures = self.check_chunks([{'t': ['dharmaḥ'], 'gloss_ru': [{name: ['invalid']}]}])
                self.assertTrue(any(name + ' must be a string or null' in line for line in failures), failures)

    def test_nullable_and_short_optional_slots_and_empty_chunk_remain_valid(self):
        self.assertEqual([], self.check_chunks([
            {'t': ['dharmaḥ', 'yogaḥ'], 'lemma_slp1': ['Darma', None],
             'gloss_ru': [{'surface': None, 'lemma': 'fixture'}, None]},
            {'t': ['agniḥ'], 'lemma_slp1': [], 'gloss_ru': []},
            {'t': ['rāmaḥ'], 'lemma_slp1': None, 'gloss_ru': None},
            {'t': ['namaḥ'], 'gloss_ru': [[]]},
            {'t': []},
        ]))


if __name__ == '__main__':
    unittest.main()
