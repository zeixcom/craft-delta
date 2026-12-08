<?php

declare(strict_types=1);

/**
 * Inline field editing on the review page — end-to-end over HTTP.
 *
 * Drives the real `craft-delta/workflow/edit-field(-form)` endpoints with a
 * logged-in session (CSRF, permissions, JSON), then checks the draft, the
 * canonical entry and the review state in the database. Covers: title, Plain
 * Text and CKEditor saves; the diff in the response; the atom list; the
 * conflict guard; the unsupported-field guard; the approval reset; the
 * permission rule; a closed review; and that only the requested site is saved.
 *
 * Requires the fixture users (run setup-workflow-users first).
 * Override the target with CRAFT_DELTA_SMOKE_BASE_URL (default http://localhost).
 *
 * Invoke via: `ddev craft craft-delta/smoke/review-edit-field`
 */

use craft\elements\Entry;
use craft\elements\User;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use zeixcom\craftdelta\Delta;
use zeixcom\craftdelta\models\Review;
use zeixcom\craftdelta\models\ReviewReviewer;
use zeixcom\craftdelta\records\ReviewReviewerRecord;

require __DIR__ . '/_guard.php';

const PASSWORD = 'DeltaTest!2026';
const NS = 'deltaEdit';

function passed(bool $increment = false): int
{
    static $count = 0;
    return $increment ? ++$count : $count;
}

function out(string $message): void
{
    echo $message . PHP_EOL;
}

function bail(string $message): never
{
    fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
    exit(1);
}

function check(bool $ok, string $label): void
{
    if (!$ok) {
        bail($label);
    }
    passed(true);
    out("  ✓ $label");
}

/** @return array{client: Client, csrf: string} */
function login(string $username): array
{
    $host = parse_url(Craft::$app->getSites()->getPrimarySite()->getBaseUrl(), PHP_URL_HOST);
    $client = new Client([
        'base_uri' => rtrim(getenv('CRAFT_DELTA_SMOKE_BASE_URL') ?: 'http://localhost', '/') . '/',
        'cookies' => new CookieJar(),
        'http_errors' => false,
        'verify' => false,
        'allow_redirects' => false,
        'headers' => ['Host' => $host, 'Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest'],
    ]);
    $csrf = static fn() => (string)(json_decode((string)$client->get('admin/actions/users/session-info')->getBody(), true)['csrfTokenValue'] ?? '');

    $response = $client->post('admin/actions/users/login', [
        'headers' => ['X-CSRF-Token' => $csrf()],
        'json' => ['loginName' => $username, 'password' => PASSWORD],
    ]);
    if ($response->getStatusCode() !== 200) {
        bail("Login as $username failed (HTTP {$response->getStatusCode()}): " . substr((string)$response->getBody(), 0, 200));
    }

    return ['client' => $client, 'csrf' => $csrf()];
}

/** @return array{0: int, 1: array<string, mixed>} */
function post(array $session, string $action, array $body): array
{
    $response = $session['client']->post("admin/actions/craft-delta/workflow/$action", [
        'headers' => ['X-CSRF-Token' => $session['csrf']],
        'json' => $body,
    ]);
    return [$response->getStatusCode(), json_decode((string)$response->getBody(), true) ?? []];
}

function get(array $session, string $action, array $query): int
{
    return $session['client']->get("admin/actions/craft-delta/workflow/$action", ['query' => $query])->getStatusCode();
}

function freshDraft(int $draftId, int $siteId): Entry
{
    return Entry::find()->draftId($draftId)->siteId($siteId)->status(null)->one() ?? bail("Draft $draftId missing.");
}

echo "── Review inline field edit smoke test ──\n";

$author = User::find()->username('delta.author')->status(null)->one();
$reviewer = User::find()->username('delta.reviewer')->status(null)->one();
if (!$author instanceof User || !$reviewer instanceof User) {
    bail('delta.author / delta.reviewer missing — run craft-delta/smoke/setup-workflow-users first.');
}

$plugin = Delta::getInstance();
$canonical = Entry::find()->section('deltaTest')->status(null)->drafts(false)->revisions(false)->one();
if (!$canonical instanceof Entry) {
    bail('No canonical deltaTest entry found.');
}
$siteId = (int)$canonical->siteId;
$canonicalTitle = $canonical->title;
$canonicalPlain = (string)$canonical->getFieldValue('deltaTestPlainText');
out("Canonical: \"$canonicalTitle\" (id={$canonical->id}, site=$siteId)");

Craft::$app->getUser()->setIdentity($author);
$draft = Craft::$app->getDrafts()->createDraft($canonical, $author->id, 'Edit-field smoke');
$draft->title = $canonicalTitle . ' [typo]';
$draft->setFieldValue('deltaTestPlainText', 'Helo wrold');
$draft->setFieldValue('deltaTestRichText', '<p>Rich <strong>txet</strong></p>');
if (!Craft::$app->getElements()->saveElement($draft)) {
    bail('Could not save draft: ' . json_encode($draft->getErrors()));
}
$draftId = (int)$draft->draftId;
$review = $plugin->workflow->submit($draft, [(int)$reviewer->id], $author);
out("Draft draftId=$draftId, review id={$review->id}");

$session = login('delta.author');
$base = ['reviewId' => $review->id, 'siteId' => $siteId];
$stamp = fn() => freshDraft($draftId, $siteId)->dateUpdated->format(\DateTimeInterface::ATOM);

echo "\nForm endpoint\n";
foreach (['title', 'deltaTestPlainText', 'deltaTestRichText', 'deltaTestEmail', 'deltaTestLightswitch', 'deltaTestDropdown', 'deltaTestEntries', 'deltaTestTable', 'contentElements'] as $handle) {
    check(get($session, 'edit-field-form', $base + ['fieldHandle' => $handle]) === 200, "edit-field-form serves $handle");
}
check(get($session, 'edit-field-form', $base + ['fieldHandle' => 'slug']) === 200, 'edit-field-form serves slug');
check(get($session, 'edit-field-form', $base + ['fieldHandle' => 'nope']) === 403, 'edit-field-form refuses an unknown handle');
$form = json_decode((string)$session['client']->get('admin/actions/craft-delta/workflow/edit-field-form', ['query' => $base + ['fieldHandle' => 'title']])->getBody(), true) ?? [];
check(($form['sourceUpdatedAt'] ?? '') === $stamp(), 'edit-field-form carries the draft timestamp for the conflict guard');

echo "\nSaving\n";
[$status, $data] = post($session, 'edit-field', $base + ['fieldHandle' => 'title', 'sourceUpdatedAt' => $stamp(), NS => ['title' => 'Fixed title']]);
check($status === 200 && ($data['success'] ?? false), 'title saves');
check(freshDraft($draftId, $siteId)->title === 'Fixed title', 'title is stored on the draft');
check(Entry::find()->id($canonical->id)->status(null)->one()->title === $canonicalTitle, 'canonical title is untouched');
check(str_contains($data['fieldHtml'] ?? '', 'data-atom-id="field:title"'), 'response re-renders the title diff with its atom');
check(in_array('field:title', $data['atoms'] ?? [], true), 'response lists field:title as an available atom');
check(($data['sourceUpdatedAt'] ?? '') === $stamp(), 'response carries the new draft timestamp');

[$status, $data] = post($session, 'edit-field', $base + ['fieldHandle' => 'deltaTestPlainText', 'sourceUpdatedAt' => $stamp(), NS => ['deltaTestPlainText' => 'Hello world']]);
check($status === 200 && freshDraft($draftId, $siteId)->getFieldValue('deltaTestPlainText') === 'Hello world', 'Plain Text saves');

[$status, $data] = post($session, 'edit-field', $base + ['fieldHandle' => 'deltaTestRichText', 'sourceUpdatedAt' => $stamp(), NS => ['deltaTestRichText' => '<p>Rich <strong>text</strong></p>']]);
check($status === 200 && str_contains((string)freshDraft($draftId, $siteId)->getFieldValue('deltaTestRichText'), 'text'), 'CKEditor saves');

[$status, $data] = post($session, 'edit-field', $base + ['fieldHandle' => 'deltaTestPlainText', 'sourceUpdatedAt' => $stamp(), NS => ['deltaTestPlainText' => $canonicalPlain]]);
check($status === 200 && !in_array('field:deltaTestPlainText', $data['atoms'] ?? [], true), 'reverting to the canonical value drops the atom');
check(str_contains($data['fieldHtml'] ?? '', 'delta-field-unchanged'), 'reverted field renders as unchanged');

[$status, $data] = post($session, 'edit-field', $base + ['fieldHandle' => 'slug', 'sourceUpdatedAt' => $stamp(), NS => ['slug' => 'fixed-slug']]);
check($status === 200 && freshDraft($draftId, $siteId)->slug === 'fixed-slug', 'slug saves');
[$status, $data] = post($session, 'edit-field', $base + ['fieldHandle' => 'deltaTestEmail', 'sourceUpdatedAt' => $stamp(), NS => ['deltaTestEmail' => 'fixed@example.com']]);
check($status === 200 && freshDraft($draftId, $siteId)->getFieldValue('deltaTestEmail') === 'fixed@example.com', 'Email saves');
[$status, $data] = post($session, 'edit-field', $base + ['fieldHandle' => 'deltaTestLightswitch', 'sourceUpdatedAt' => $stamp(), NS => ['deltaTestLightswitch' => '1']]);
check($status === 200 && freshDraft($draftId, $siteId)->getFieldValue('deltaTestLightswitch') === true, 'Lightswitch saves');
[$status, $data] = post($session, 'edit-field', $base + ['fieldHandle' => 'deltaTestNumber', 'sourceUpdatedAt' => $stamp(), NS => ['deltaTestNumber' => '42']]);
check($status === 200 && (int)freshDraft($draftId, $siteId)->getFieldValue('deltaTestNumber') === 42, 'Number saves');

$beforeEmail = freshDraft($draftId, $siteId)->getFieldValue('deltaTestEmail');
[$status, $data] = post($session, 'edit-field', $base + ['fieldHandle' => 'deltaTestEmail', 'refresh' => '1', 'sourceUpdatedAt' => $stamp(), NS => ['deltaTestEmail' => 'ignored@example.com']]);
check($status === 200 && freshDraft($draftId, $siteId)->getFieldValue('deltaTestEmail') === $beforeEmail && ($data['fieldHtml'] ?? '') !== '', 'a refresh request stores nothing and re-renders the field');
[$status, $data] = post($session, 'edit-field', $base + ['fieldHandle' => 'smokeAddresses', 'sourceUpdatedAt' => $stamp()]);
check($status === 200 && ($data['fieldHtml'] ?? '') !== '', 'a field that posts no value (nested elements) just re-renders');

echo "\nGuards\n";
$before = freshDraft($draftId, $siteId);
[$status, $data] = post($session, 'edit-field', $base + ['fieldHandle' => 'title', 'sourceUpdatedAt' => '2001-01-01T00:00:00+00:00', NS => ['title' => 'Stale overwrite']]);
check($status === 409 && ($data['errorCode'] ?? '') === 'conflict', 'a stale timestamp is refused with 409');
check(freshDraft($draftId, $siteId)->title === $before->title, 'the conflicting save did not overwrite the draft');
check(($data['fieldHtml'] ?? '') !== '' && !isset($data['sourceUpdatedAt']), 'conflict reloads the field and does not hand out a new timestamp');

[$status] = post($session, 'edit-field', $base + ['fieldHandle' => 'nope', 'sourceUpdatedAt' => $stamp(), NS => ['nope' => 'x']]);
check($status === 403, 'an unknown handle is refused on save');
[$status] = post($session, 'edit-field', $base + ['fieldHandle' => 'title', 'sourceUpdatedAt' => $stamp(), NS => ['title' => ['array']]]);
check($status === 422 && freshDraft($draftId, $siteId)->title === 'Fixed title', 'a non-string value is refused');
[$status] = post($session, 'edit-field', $base + ['fieldHandle' => 'title', 'sourceUpdatedAt' => $stamp(), NS => ['title' => '']]);
check($status === 422 && freshDraft($draftId, $siteId)->title === 'Fixed title', 'an empty title fails validation and is not saved');

echo "\nPermissions\n";
$reviewerSession = login('delta.reviewer');
$expected = freshDraft($draftId, $siteId)->canSave($reviewer) ? 200 : 403;
[$status] = post($reviewerSession, 'edit-field', $base + ['fieldHandle' => 'title', 'sourceUpdatedAt' => $stamp(), NS => ['title' => 'By reviewer']]);
check($status === $expected, "reviewer gets HTTP $expected, matching Entry::canSave");

$outsider = User::find()->username('delta.outsider')->status(null)->one();
if ($outsider instanceof User) {
    Craft::$app->getElements()->deleteElement($outsider, true);
}
$outsider = new User(['username' => 'delta.outsider', 'email' => 'delta.outsider@example.test', 'newPassword' => PASSWORD]);
if (!Craft::$app->getElements()->saveElement($outsider)) {
    bail('Could not create delta.outsider: ' . json_encode($outsider->getErrors()));
}
Craft::$app->getUsers()->activateUser($outsider);
Craft::$app->getUserPermissions()->saveUserPermissions((int)$outsider->id, ['accessCp']);
$outsiderSession = login('delta.outsider');
$title = freshDraft($draftId, $siteId)->title;
check(get($outsiderSession, 'edit-field-form', $base + ['fieldHandle' => 'title']) === 403, 'a user without access to the review gets no editor');
[$status] = post($outsiderSession, 'edit-field', $base + ['fieldHandle' => 'title', 'sourceUpdatedAt' => $stamp(), NS => ['title' => 'By outsider']]);
check($status === 403 && freshDraft($draftId, $siteId)->title === $title, 'a user without access to the review cannot save');

echo "\nApproval reset\n";
Craft::$app->getUser()->setIdentity($reviewer);
$review = $plugin->workflow->getById($review->id);
$review = $plugin->workflow->approve($review, $reviewer);
check($review->isApproved(), 'reviewer approved the review');
$session = login('delta.author');
[$status] = post($session, 'edit-field', $base + ['fieldHandle' => 'title', 'sourceUpdatedAt' => $stamp(), NS => ['title' => 'Edited after approval']]);
check($status === 200, 'author edits after the approval');
$verdict = ReviewReviewerRecord::find()->where(['reviewId' => $review->id, 'userId' => $reviewer->id, 'round' => $review->round])->one();
check($verdict !== null && $verdict->verdict === ReviewReviewer::VERDICT_PENDING, "reviewer's approval is back to pending");
check($plugin->workflow->getById($review->id)->state === Review::STATE_OPEN, 'review is open again');

echo "\nOther sites\n";
$otherSiteId = null;
foreach ($canonical->getSupportedSites() as $info) {
    $sid = (int)(is_array($info) ? $info['siteId'] : $info);
    if ($sid !== $siteId && Entry::find()->draftId($draftId)->siteId($sid)->status(null)->one() instanceof Entry) {
        $otherSiteId = $sid;
        break;
    }
}
if ($otherSiteId === null) {
    out('  (skipped: the entry has no second site draft)');
} else {
    $otherBefore = freshDraft($draftId, $otherSiteId)->title;
    [$status] = post($session, 'edit-field', $base + ['fieldHandle' => 'title', 'sourceUpdatedAt' => $stamp(), NS => ['title' => 'Site one only']]);
    check($status === 200 && freshDraft($draftId, $otherSiteId)->title === $otherBefore, 'saving one site leaves the other site untouched');
}

echo "\nClosed review\n";
Craft::$app->getUser()->setIdentity($author);
$plugin->workflow->withdraw($plugin->workflow->getById($review->id), $author);
$titleBeforeClosed = freshDraft($draftId, $siteId)->title;
[$status] = post($session, 'edit-field', $base + ['fieldHandle' => 'title', 'sourceUpdatedAt' => $stamp(), NS => ['title' => 'Too late']]);
check($status === 403 && freshDraft($draftId, $siteId)->title === $titleBeforeClosed, 'a withdrawn review refuses edits');

Craft::$app->getElements()->deleteElement(freshDraft($draftId, $siteId), true);
Craft::$app->getElements()->deleteElement($outsider, true);

out("\n══ ALL " . passed() . " CHECKS PASSED — inline field edit is solid ══");
exit(0);
