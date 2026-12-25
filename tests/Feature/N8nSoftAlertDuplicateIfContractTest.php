<?php

declare(strict_types=1);

namespace Tests\Feature;

use ReflectionMethod;
use Tests\Support\N8n\MockGithub;
use Tests\Support\N8n\SoftAlertWorkflowReplay;
use Tests\Support\N8n\WorkflowGlueException;
use Tests\TestCase;

/**
 * H8562 live-fix contract (27-11-2026, execution 17395): the "IF we are the
 * duplicate" branch must be a NUMBER comparison with an explicit value2.
 * A boolean condition without value2 evaluates true on BOTH branches in real
 * n8n, so every fresh, unique fingerprint self-closed the issue it had just
 * created — repeated deliveries converged, but a NEW class was lost.
 *
 * Split from N8nSoftAlertWorkflowContractTest to stay under the token-size
 * gate; rationale: docs/ops/SOFT_ALERT_WEBHOOK.md §4.
 */
final class N8nSoftAlertDuplicateIfContractTest extends TestCase
{
    private const EXPORT = 'docs/n8n/soft-alert-to-github-issue.workflow.json';

    /** @return array<string, array<string, mixed>> */
    private function nodesByName(): array
    {
        $export = json_decode((string) file_get_contents(base_path(self::EXPORT)), true);
        $byName = [];
        foreach ((array) ($export['nodes'] ?? []) as $node) {
            $byName[(string) $node['name']] = $node;
        }

        return $byName;
    }

    /** The duplicate branch only opens on a rival: number/larger/0, never a valueless boolean. */
    public function test_duplicate_if_is_a_number_comparison_not_a_valueless_boolean(): void
    {
        $node = $this->nodesByName()['IF we are the duplicate'] ?? [];
        $conditions = (array) ($node['parameters']['conditions'] ?? []);

        $this->assertArrayHasKey('number', $conditions, 'duplicate IF must be a number comparison');
        $this->assertArrayNotHasKey('boolean', $conditions, 'a valueless boolean condition is always true in real n8n');

        $cond = (array) ($conditions['number'][0] ?? []);
        $this->assertSame('={{ $json.rivals_count }}', $cond['value1'] ?? null);
        $this->assertSame('larger', $cond['operation'] ?? null);
        $this->assertSame(0, $cond['value2'] ?? null, 'the duplicate branch opens only when a rival exists');
    }

    /** No IF node in the export may rely on an implicit value2 — that shape has no replay mirror. */
    public function test_no_if_condition_relies_on_an_implicit_value2(): void
    {
        foreach ($this->nodesByName() as $name => $node) {
            if (($node['type'] ?? '') !== 'n8n-nodes-base.if') {
                continue;
            }

            foreach ((array) ($node['parameters']['conditions'] ?? []) as $type => $list) {
                foreach ((array) $list as $condition) {
                    $this->assertArrayHasKey('value2', (array) $condition, "{$name}: {$type} condition must carry an explicit value2");
                }
            }
        }
    }

    /** Negative control: the replay refuses a valueless boolean instead of replaying green against it. */
    public function test_replay_refuses_a_valueless_boolean_condition(): void
    {
        $method = new ReflectionMethod(SoftAlertWorkflowReplay::class, 'conditionValue2');
        $method->setAccessible(true);

        $this->expectException(WorkflowGlueException::class);
        $this->expectExceptionMessage('boolean IF condition without value2');

        $method->invoke(
            new SoftAlertWorkflowReplay(new MockGithub, []),
            ['value1' => '={{ $json.rivals_count > 0 }}'],
            'boolean',
            [],
            'IF we are the duplicate',
        );
    }
}
