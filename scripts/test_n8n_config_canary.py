#!/usr/bin/env python3
"""Tests for `scripts/n8n_config_canary.py` - hermetic, no live n8n.

    python3 -m unittest scripts/test_n8n_config_canary.py -v
"""

import argparse
import json
import os
import sys
import tempfile
import unittest

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import n8n_config_canary as canary  # noqa: E402


def node(name, ntype, params, tv=1):
    return {"name": name, "type": ntype, "typeVersion": tv, "parameters": params}


def workflow(url="https://example.com", text="hello", active=True):
    return {
        "id": "wf1",
        "name": "Test workflow",
        "active": active,
        "triggerCount": 1,
        "nodes": [
            node("Trigger", "n8n-nodes-base.telegramTrigger", {"updates": ["message"]}),
            node("HTTP", "n8n-nodes-base.httpRequest", {"url": url, "options": {}}),
            node("Send", "n8n-nodes-base.telegram", {"text": text}),
            node("Note", canary.STICKY_TYPE, {"content": "just a note"}),
        ],
        "connections": {
            "Trigger": {"main": [[{"node": "HTTP"}]]},
            "HTTP": {"main": [[{"node": "Send"}]]},
        },
    }


class NormalizeTest(unittest.TestCase):
    def test_sticky_notes_dropped_and_connections_flattened(self):
        wf = canary.normalize_workflow(workflow())
        self.assertEqual([n["name"] for n in wf["nodes"]], ["HTTP", "Send", "Trigger"])
        self.assertEqual(wf["connections"]["Trigger"], {"main": [["HTTP"]]})

    def test_credentials_keep_name_only(self):
        row = workflow()
        row["nodes"][2]["credentials"] = {"telegramApi": {"id": "abc", "name": "Telegram account"}}
        wf = canary.normalize_workflow(row)
        send = next(n for n in wf["nodes"] if n["name"] == "Send")
        self.assertEqual(send["credentials"], {"telegramApi": "Telegram account"})


class DiffTest(unittest.TestCase):
    def snapshot(self, wf):
        return canary.snapshot([wf])

    def test_emptied_parameter_is_critical(self):
        old = self.snapshot(workflow(text="hello"))
        new = self.snapshot(workflow(text=""))
        findings = canary.diff_snapshots(old, new)
        codes = {f["code"] for f in findings}
        self.assertIn("PARAMETERS_EMPTIED", codes)
        crit = [f for f in findings if f["severity"] == canary.SEV_CRIT]
        self.assertEqual(crit[0]["node"], "Send")
        self.assertEqual(crit[0]["path"], "parameters.text")

    def test_lost_key_is_critical(self):
        old = self.snapshot(workflow())
        wf = workflow()
        del wf["nodes"][1]["parameters"]["url"]
        new = self.snapshot(wf)
        findings = canary.diff_snapshots(old, new)
        self.assertTrue(any(f["code"] == "PARAMETERS_LOST" and f["severity"] == canary.SEV_CRIT
                            for f in findings))

    def test_added_parameter_is_only_a_warning(self):
        old = self.snapshot(workflow())
        wf = workflow()
        wf["nodes"][1]["parameters"]["method"] = "GET"
        new = self.snapshot(wf)
        findings = canary.diff_snapshots(old, new)
        self.assertEqual({f["severity"] for f in findings}, {canary.SEV_INFO})

    def test_removed_node_and_connection_are_critical(self):
        old = self.snapshot(workflow())
        wf = workflow()
        wf["nodes"] = [n for n in wf["nodes"] if n["name"] != "Send"]
        wf["connections"]["HTTP"] = {"main": [[]]}
        new = self.snapshot(wf)
        codes = {f["code"] for f in canary.diff_snapshots(old, new)}
        self.assertIn("NODE_REMOVED", codes)
        self.assertIn("CONN_LOST", codes)

    def test_deactivated_is_warning_deleted_is_critical(self):
        old = self.snapshot(workflow())
        new = canary.snapshot([workflow(active=False)])
        findings = canary.diff_snapshots(old, new)
        self.assertEqual([f["code"] for f in findings], ["WF_DEACTIVATED"])
        gone = canary.snapshot([])
        findings = canary.diff_snapshots(old, gone)
        self.assertEqual(findings[0]["code"], "WF_DELETED")
        self.assertEqual(findings[0]["severity"], canary.SEV_CRIT)

    def test_secret_values_never_reach_a_finding(self):
        secret = "123456:SUPERSECRETTOKEN"
        old = self.snapshot(workflow())
        wf = workflow()
        wf["nodes"][1]["parameters"]["url"] = secret
        new = self.snapshot(wf)
        findings = canary.diff_snapshots(old, new)
        blob = json.dumps(findings, ensure_ascii=False)
        self.assertNotIn(secret, blob)
        self.assertNotIn("SUPERSECRET", blob)


class LintTest(unittest.TestCase):
    def test_dangling_connection(self):
        wf = canary.normalize_workflow(workflow())
        wf["connections"]["Send"] = {"main": [["Ghost"]]}
        codes = {f["code"] for f in canary.lint_workflow(wf)}
        self.assertIn("LINT_DANGLING", codes)

    def test_missing_node_in_expression(self):
        wf = canary.normalize_workflow(workflow(text="={{ $('Missing').item.json.x }}"))
        findings = canary.lint_workflow(wf)
        ref = [f for f in findings if f["code"] == "LINT_EXPR_NODE_REF"]
        self.assertEqual(len(ref), 1)
        self.assertEqual(ref[0]["severity"], canary.SEV_CRIT)

    def test_no_trigger_is_a_warning(self):
        wf = canary.normalize_workflow(workflow())
        wf["nodes"] = [n for n in wf["nodes"] if n["type"] != "n8n-nodes-base.telegramTrigger"]
        findings = canary.lint_workflow(wf)
        self.assertTrue(any(f["code"] == "LINT_NO_TRIGGER" and f["severity"] == canary.SEV_WARN
                            for f in findings))

    def test_duplicate_node_names(self):
        wf = canary.normalize_workflow(workflow())
        wf["nodes"].append(dict(wf["nodes"][0]))
        codes = {f["code"] for f in canary.lint_workflow(wf)}
        self.assertIn("LINT_DUP_NODE_NAME", codes)


class RunTest(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.mkdtemp(prefix="n8n-canary-test-")
        self.alerts = os.path.join(self.tmp, "alerts.txt")
        self.sink = os.path.join(self.tmp, "sink.py")
        with open(self.sink, "w", encoding="utf-8") as fh:
            fh.write(canary._SINK)
        self.state = os.path.join(self.tmp, "state")
        self.export = os.path.join(self.tmp, "export.json")

    def write_export(self, wf):
        canary.save_json(self.export, {"workflows": [wf]})

    def run_canary(self, accept=False):
        ns = argparse.Namespace(
            export=self.export, db=None, state_dir=self.state, keep=5,
            alert_cmd=[sys.executable, self.sink, self.alerts], no_alert=False,
            accept=accept, json=False, quiet=True, selftest=False,
        )
        return canary.run_once(ns)

    def alert_count(self):
        if not os.path.exists(self.alerts):
            return 0
        with open(self.alerts, encoding="utf-8") as fh:
            return fh.read().count("SUBJECT=")

    def test_init_then_wash_alerts_once_then_accepts(self):
        self.write_export(workflow())
        self.assertEqual(self.run_canary(), canary.EXIT_OK)
        self.assertEqual(self.run_canary(), canary.EXIT_OK)
        self.assertEqual(self.alert_count(), 0)

        self.write_export(workflow(text=""))
        self.assertEqual(self.run_canary(), canary.EXIT_ALERT)
        self.assertEqual(self.alert_count(), 1)
        self.assertEqual(self.run_canary(), canary.EXIT_ALERT)  # dedup
        self.assertEqual(self.alert_count(), 1)

        self.assertEqual(self.run_canary(accept=True), canary.EXIT_OK)
        self.assertEqual(self.run_canary(), canary.EXIT_OK)
        self.assertEqual(self.alert_count(), 1)

    def test_history_rotation(self):
        self.write_export(workflow())
        for _ in range(7):
            self.run_canary()
        kept = os.listdir(os.path.join(self.state, "history"))
        self.assertEqual(len(kept), 5)


if __name__ == "__main__":
    unittest.main()
