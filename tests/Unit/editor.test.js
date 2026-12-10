import { test } from 'node:test';
import assert from 'node:assert/strict';
import { validLink } from '../../resources/js/editor.js';

test('visual links accept explicit web/email addresses and reject executable or incomplete targets', () => {
    for (const link of ['https://example.test/record?id=101#details','http://main2/tp/sonderauftraege.php','mailto:reporter.family@example.test',' https://example.test/record ']) assert.equal(validLink(link),true,link);
    for (const link of ['javascript:alert(1)','data:text/html,<script>','file:///etc/passwd','//example.test','https://','mailto:not-an-address','https://example.test/a b','']) assert.equal(validLink(link),false,link);
});
