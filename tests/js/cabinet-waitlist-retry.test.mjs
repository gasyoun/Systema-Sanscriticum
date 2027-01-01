import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import vm from 'node:vm';

const blade = readFileSync(new URL('../../resources/views/student/partials/waitlist-card.blade.php', import.meta.url), 'utf8');
const source = blade.match(/<script>([\s\S]*?)<\/script>/)[1];

for (const failure of ['server', 'network']) {
    test('cabinet waitlist allows retry after ' + failure + ' failure', async () => {
        const count = { textContent: 2 };
        const button = {
            disabled: false, textContent: 'Голосовать', outerHTML: '',
            dataset: { waitlistVoteUrl: '/online/zhdun/vote' },
            closest: () => ({ querySelector: s => s === '[data-waitlist-count]' ? count : { value: 'weekday_evening' } }),
        };
        const requests = [];
        const fetch = async (url, options) => {
            requests.push({ url, options });
            if (requests.length === 1) {
                if (failure === 'network') throw new Error('synthetic offline');
                return { status: 500, json: async () => ({ ok: false }) };
            }
            return { status: 200, json: async () => ({ ok: true, votes: 3 }) };
        };
        const component = vm.runInNewContext(source + ';waitlistVote()', {
            fetch, document: { querySelector: () => ({ content: 'synthetic' }) }, window: { location: { href: '' } },
        });
        await component.vote('fixture-course', button);
        assert.equal(button.disabled, false);
        assert.match(button.textContent, /повторить/);
        assert.equal(count.textContent, 2);
        await component.vote('fixture-course', button);
        assert.equal(count.textContent, 3);
        assert.match(button.outerHTML, /Голос учтен/);
        assert.equal(requests.length, 2);
        assert.equal(requests[0].url, '/online/zhdun/vote');
        assert.equal(requests[0].options.body, requests[1].options.body);
        assert.deepEqual(JSON.parse(requests[1].options.body), { slug: 'fixture-course', slot_preference: 'weekday_evening' });
        assert.equal(requests[1].options.headers['X-CSRF-TOKEN'], 'synthetic');
    });
}
