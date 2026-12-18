"""Offline contract checks for the recording route patcher."""

import contextlib
import copy
import io
import json
from pathlib import Path
import subprocess
import tempfile
import unittest

from n8n_zoom14_course_route_guard import PatchError, main, patch_bundle


SETTINGS, TITLES = 'Settings найдена?', 'Titles найдены?'
FIRST, SECOND = 'Get row(s) in sheet', 'Get row(s) in sheet1'
GUARDS = ['Recording route guard (Settings)', 'Recording route guard (Titles)']
ERROR_NODES = ['Дедуп-чистка: страж', 'Дедуп-чистка: uuid и стадия']


def edges(*targets):
    return {'main': [[{'node': name, 'type': 'main', 'index': 0}] for name in targets]}


def fixture():
    def node(name, kind, version=1, **attributes):
        return dict(name=name, id='fixture:' + name, type='n8n-nodes-base.' + kind,
                    typeVersion=version, position=[0, 0], **attributes)

    sheets = [node(name, 'googleSheets', 4.7, alwaysOutputData=True, parameters={
        'filtersUI': {'values': [{'lookupColumn': column, 'lookupValue': '={{ $json.fixture }}'}]},
        'options': {},
    }) for name, column in [(FIRST, 'meeting_id'), (SECOND, 'chat_id')]]
    outlets = ['Format Title', 'TG: нет Settings-строки', 'TG: нет Titles-строки']
    names = json.dumps(['Switch', SETTINGS, TITLES, 'Format Title'], ensure_ascii=False)
    return {
        'main': {
            'id': 'main-fixture', 'settings': {'errorWorkflow': 'error-fixture'},
            'nodes': sheets + [node(SETTINGS, 'if', 2.2), node(TITLES, 'if', 2.2)] + [
                node(name, 'noOp') for name in outlets
            ] + [node('Unrelated Sheet', 'googleSheets', 4.7)],
            'connections': {
                FIRST: edges(SETTINGS), SECOND: edges(TITLES),
                SETTINGS: edges(SECOND, outlets[1]), TITLES: edges(outlets[0], outlets[2]),
            },
        },
        'error': {
            'id': 'error-fixture', 'connections': {},
            'nodes': [
                node(ERROR_NODES[0], 'code', 2, parameters={
                    'jsCode': f'// before\nconst PRE_DOWNLOAD = {names};\n// after\n',
                }),
                node(ERROR_NODES[1], 'code', 2, parameters={
                    'jsCode': f'// before\nconst PRE = new Set({names});\n// after\n',
                }),
            ],
        },
    }


def node_by_name(workflow, name):
    return next(node for node in workflow['nodes'] if node['name'] == name)


def evaluate(code, rows):
    harness = '''
const {code, rows} = JSON.parse(require('node:fs').readFileSync(0, 'utf8'));
try {
  const result = require('node:vm').runInNewContext(`(() => { ${code}\n })()`,
    {$input: {all: () => rows}}, {timeout: 100});
  console.log(JSON.stringify({result}));
} catch (error) { console.log(JSON.stringify({error: error.message})); }
'''
    completed = subprocess.run(['node', '-e', harness], check=True, capture_output=True,
                               text=True, input=json.dumps({'code': code, 'rows': rows}), timeout=10)
    return json.loads(completed.stdout)


class RecordingRouteGuardTest(unittest.TestCase):
    def test_both_guards_leave_the_original_branches_in_place(self):
        before = fixture()
        saved = copy.deepcopy(before)
        after = patch_bundle(before)
        self.assertEqual(before, saved)
        for lookup, old_if, guard in zip((FIRST, SECOND), (SETTINGS, TITLES), GUARDS):
            self.assertEqual(after['main']['connections'][lookup], edges(guard))
            self.assertEqual(after['main']['connections'][guard], edges(old_if))
            self.assertEqual(after['main']['connections'][old_if], saved['main']['connections'][old_if])
            self.assertIs(node_by_name(after['main'], lookup)['parameters']['options']['returnFirstMatch'], False)
            self.assertEqual(node_by_name(after['main'], guard)['onError'], 'stopWorkflow')
        self.assertEqual(node_by_name(after['main'], 'Unrelated Sheet'), node_by_name(before['main'], 'Unrelated Sheet'))
        self.assertEqual(before['main']['settings'], after['main']['settings'])

    def test_executed_guard_holds_either_row_order_and_preserves_single_items(self):
        patched = patch_bundle(fixture())
        row_1 = {'json': {'course_id': 447}, 'binary': {'file': {'id': 'fixture'}}, 'pairedItem': {'item': 9}}
        row_2 = {'json': {'course_id': 448}}
        for name in GUARDS:
            code = node_by_name(patched['main'], name)['parameters']['jsCode']
            with self.subTest(stage=name):
                for rows in [[row_1, row_2], [row_2, row_1]]:
                    self.assertIn('RECORDING_ROUTE_AMBIGUOUS', evaluate(code, rows)['error'])
                self.assertEqual(evaluate(code, [])['result'], [])
                self.assertEqual(evaluate(code, [{'json': {}}])['result'], [{'json': {}, 'pairedItem': {'item': 0}}])
                self.assertEqual(evaluate(code, [row_1])['result'], [dict(row_1, pairedItem={'item': 0})])

    def test_error_handler_allows_both_guards_in_both_stages(self):
        after = patch_bundle(fixture())
        expected = ['Switch', SETTINGS, TITLES, 'Format Title', *GUARDS]
        for name in ERROR_NODES:
            source = node_by_name(after['error'], name)['parameters']['jsCode']
            self.assertTrue(source.startswith('// before\n'))
            self.assertTrue(source.endswith('\n// after\n'))
            self.assertEqual(json.loads(source[source.index('['):source.rindex(']') + 1]), expected)

    def test_refuses_parallel_routes_and_stale_dedup_lists(self):
        with self.subTest('extra outgoing route'):
            drifted = fixture()
            drifted['main']['connections'][FIRST]['main'].append(edges('Format Title')['main'][0])
            with self.assertRaises(PatchError):
                patch_bundle(drifted)
        with self.subTest('unguarded inbound route'):
            drifted = fixture()
            drifted['main']['connections']['Unrelated Sheet'] = edges(TITLES)
            with self.assertRaises(PatchError):
                patch_bundle(drifted)
        with self.subTest('missing retry entry'):
            drifted = fixture()
            drifted['error']['nodes'][0]['parameters']['jsCode'] = 'const PRE_DOWNLOAD = ["Switch"];'
            with self.assertRaises(PatchError):
                patch_bundle(drifted)

    def test_refuses_wrong_bound_error_handler_and_repeat_patch(self):
        before = fixture()
        before['main']['settings']['errorWorkflow'] = 'different-handler'
        with self.assertRaises(PatchError):
            patch_bundle(before)
        with self.assertRaises(PatchError):
            patch_bundle(patch_bundle(fixture()))

    def test_cli_creates_a_private_output_and_never_overwrites(self):
        with tempfile.TemporaryDirectory() as tmp:
            source, output = Path(tmp, 'input.json'), Path(tmp, 'output.json')
            original = json.dumps(fixture())
            source.write_text(original, encoding='utf-8')
            self.assertEqual(main(['patcher', str(source), str(output)]), 0)
            self.assertEqual(output.stat().st_mode & 0o777, 0o600)
            patched = output.read_bytes()
            with contextlib.redirect_stderr(io.StringIO()):
                self.assertEqual(main(['patcher', str(source), str(output)]), 1)
            self.assertEqual(output.read_bytes(), patched)
            self.assertEqual(source.read_text(encoding='utf-8'), original)


if __name__ == '__main__':
    unittest.main()
