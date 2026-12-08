<?php

declare(strict_types=1);

namespace zeixcom\craftdelta\controllers;

use Craft;
use craft\base\Element;
use craft\base\FieldInterface;
use craft\elements\Entry;
use craft\elements\User;
use craft\helpers\AdminTable;
use craft\helpers\DateTimeHelper;
use craft\helpers\Html;
use craft\helpers\UrlHelper;
use craft\web\Controller;
use craft\web\View;
use yii\base\InvalidArgumentException;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;
use zeixcom\craftdelta\Delta;
use zeixcom\craftdelta\enums\CommentAnchorType;
use zeixcom\craftdelta\helpers\Limits;
use zeixcom\craftdelta\helpers\PlainText;
use zeixcom\craftdelta\helpers\UserName;
use zeixcom\craftdelta\i18n\TranslationKeys;
use zeixcom\craftdelta\models\DiffResult;
use zeixcom\craftdelta\models\FieldDiff;
use zeixcom\craftdelta\models\Review;
use zeixcom\craftdelta\models\ReviewComment;
use zeixcom\craftdelta\models\ReviewReviewer;
use zeixcom\craftdelta\Permissions;
use zeixcom\craftdelta\services\MergeService;

/**
 * Endpoints for the review-request workflow. The WorkflowService owns all state;
 * this controller stays thin: resolve params, enforce the native publish gate
 * where relevant, delegate, and shape the JSON response.
 *
 * @phpstan-import-type AuthenticatedReviewTuple from \zeixcom\craftdelta\types\ArrayTypes
 * @phpstan-import-type CommentJsonPayload from \zeixcom\craftdelta\types\ArrayTypes
 * @phpstan-import-type CommentJsonFields from \zeixcom\craftdelta\types\ArrayTypes
 * @phpstan-import-type CommentJsonReply from \zeixcom\craftdelta\types\ArrayTypes
 * @phpstan-import-type ReviewSummaryPayload from \zeixcom\craftdelta\types\ArrayTypes
 */
class WorkflowController extends Controller
{
    private const EDIT_NAMESPACE = 'deltaEdit';

    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        if (!Delta::getInstance()->getSettings()->enableWorkflow) {
            throw new NotFoundHttpException(Craft::t('craft-delta', TranslationKeys::REVIEW_WORKFLOW_DISABLED));
        }
        return true;
    }

    public function actionIndex(): Response
    {
        $this->requireCpRequest();
        $user = $this->requireDashboardUser();

        $request = Craft::$app->getRequest();
        $buckets = $this->availableBuckets($user);
        $keys = array_column($buckets, 'key');
        $selected = (string)$request->getParam('bucket', $keys[0] ?? 'assigned');
        if (!in_array($selected, $keys, true)) {
            $selected = $keys[0] ?? 'assigned';
        }

        // Badge count per visible bucket — the same visibility rules the table
        // uses. Capture the selected bucket's reviews to derive its status filter.
        $selectedReviews = [];
        foreach ($buckets as &$bucket) {
            $reviews = $this->visibleReviews($user, $bucket['key']);
            $bucket['count'] = count($reviews);
            if ($bucket['key'] === $selected) {
                $selectedReviews = $reviews;
            }
        }
        unset($bucket);

        // Status sub-filter: only the statuses actually present in this bucket,
        // so it never offers an empty filter and hides when there's nothing to
        // narrow (e.g. the reviewer queue is all "in review").
        $statusOptions = $this->statusOptions($selectedReviews);
        $selectedStatus = (string)$request->getParam('status', '');
        if (!in_array($selectedStatus, array_column($statusOptions, 'value'), true)) {
            $selectedStatus = '';
        }

        return $this->renderTemplate('craft-delta/index', [
            'buckets' => $buckets,
            'selectedBucket' => $selected,
            'statusOptions' => $statusOptions,
            'selectedStatus' => $selectedStatus,
        ]);
    }

    /**
     * JSON feed for the reviews dashboard's Vue admin table (one bucket at a
     * time). Visibility rules per bucket live in visibleReviews().
     */
    public function actionTableData(): Response
    {
        $this->requireCpRequest();
        $this->requireAcceptsJson();
        $user = $this->requireDashboardUser();

        $request = Craft::$app->getRequest();
        $page = max(1, (int)$request->getParam('page', 1));
        $limit = min(100, max(1, (int)$request->getParam('per_page', 50)));
        $search = trim((string)$request->getParam('search', ''));
        $sortField = (string)$request->getParam('sort.0.field', '');
        $sortDir = $request->getParam('sort.0.direction') === 'desc' ? SORT_DESC : SORT_ASC;

        // Gate the requested bucket by permission; fall back to the safe default.
        $bucket = (string)$request->getParam('bucket', 'assigned');
        $allowed = array_column($this->availableBuckets($user), 'key');
        if (!in_array($bucket, $allowed, true)) {
            $bucket = $allowed[0] ?? 'assigned';
        }

        $reviews = $this->visibleReviews($user, $bucket);

        // Optional status sub-filter from the dashboard dropdown. Any state the
        // bucket doesn't contain simply yields no rows (harmless).
        $status = (string)$request->getParam('status', '');
        if ($status !== '') {
            $reviews = array_filter($reviews, static fn(Review $r) => $r->state === $status);
        }

        $titles = $this->entryTitles($reviews); // one batched query, not getEntryById per row
        $rows = array_map(fn(Review $r) => $this->tableRow($r, $titles), $reviews);

        if ($search !== '') {
            $needle = mb_strtolower($search);
            $rows = array_filter($rows, static fn(array $r) =>
                str_contains(mb_strtolower($r['title']), $needle) || str_contains(mb_strtolower($r['statusLabel']), $needle));
        }

        // Status sorts by workflow-state rank, not the localized label text.
        $sortKey = match ($sortField) {
            '__slot:title' => 'title',
            'statusCell' => 'statusRank',
            'round' => 'round',
            default => null,
        };
        if ($sortKey !== null) {
            usort($rows, static fn(array $a, array $b) =>
                $sortDir === SORT_DESC ? ($b[$sortKey] <=> $a[$sortKey]) : ($a[$sortKey] <=> $b[$sortKey]));
        }

        $rows = array_values($rows);
        $total = count($rows);
        // Clamp the page so a stale/over-range page (e.g. after a search shrinks
        // the result set) returns the last page instead of an empty slice.
        $page = min($page, max(1, (int)ceil($total / $limit)));
        $rows = array_slice($rows, ($page - 1) * $limit, $limit);

        return $this->asSuccess(data: [
            'pagination' => AdminTable::paginationLinks($page, $total, $limit),
            'data' => $rows,
        ]);
    }

    private function requireDashboardUser(): User
    {
        $user = Craft::$app->getUser()->getIdentity();
        if (!$user || (!$user->admin && !$user->can(Permissions::SUBMIT) && !$user->can(Permissions::REVIEW))) {
            throw new ForbiddenHttpException(Craft::t('craft-delta', TranslationKeys::NOT_AUTHORIZED));
        }
        return $user;
    }

    /**
     * The dashboard tabs this user may see: assigned (reviewers), submitted
     * (authors), all (admins). Same gating as the Entries-index sources.
     *
     * @return array<int, array{key: string, label: string}>
     */
    private function availableBuckets(User $user): array
    {
        $buckets = [];
        if ($user->admin || $user->can(Permissions::REVIEW)) {
            $buckets[] = ['key' => 'assigned', 'label' => Craft::t('craft-delta', TranslationKeys::WORKFLOW_ASSIGNED_TO_ME)];
        }
        if ($user->admin || $user->can(Permissions::SUBMIT)) {
            $buckets[] = ['key' => 'submitted', 'label' => Craft::t('craft-delta', TranslationKeys::WORKFLOW_MY_SUBMISSIONS)];
        }
        if ($user->admin) {
            $buckets[] = ['key' => 'all', 'label' => Craft::t('craft-delta', TranslationKeys::WORKFLOW_ALL_REVIEWS)];
        }
        return $buckets;
    }

    /**
     * Reviews to show for a bucket. 'assigned' (reviewer queue) shows only
     * still-open reviews awaiting THIS user's verdict (matching the CP nav
     * badge). 'submitted' (author) keeps declined reviews visible so an outcome
     * never silently vanishes — a decline used to be email-only — while hiding
     * published (shipped) and cancelled (self-withdrawn). The admin 'all' bucket
     * shows everything so it stays a complete audit view.
     *
     * @return list<Review>
     */
    private function visibleReviews(User $user, string $bucket): array
    {
        $reviews = Delta::getInstance()->workflow->getReviewsForBucket($user, $bucket);
        if ($bucket === 'all') {
            return array_values($reviews);
        }
        if ($bucket === 'assigned') {
            return array_values(array_filter(
                $reviews,
                fn(Review $r) => !$r->isTerminal() && $this->awaitingVerdict($r, (int)$user->id),
            ));
        }
        // 'submitted' (author): hide outcomes that need no follow-up — published
        // (shipped) and cancelled (author withdrew it) — but KEEP declined so
        // the author still sees a rejected submission instead of it disappearing.
        return array_values(array_filter(
            $reviews,
            static fn(Review $r) => !in_array($r->state, [Review::STATE_PUBLISHED, Review::STATE_CANCELLED], true),
        ));
    }

    /** Does this user still owe a verdict on the review's current round? */
    private function awaitingVerdict(Review $review, int $userId): bool
    {
        foreach ($review->reviewers as $reviewer) {
            if ($reviewer->userId === $userId) {
                return $reviewer->verdict === ReviewReviewer::VERDICT_PENDING;
            }
        }
        return false;
    }

    /**
     * Distinct statuses present in a bucket's reviews, in a stable order, as
     * {value,label} for the dashboard's status dropdown. Empty when fewer than
     * two statuses are present (nothing worth filtering).
     *
     * @param list<Review> $reviews
     * @return list<array{value: string, label: string}>
     */
    private function statusOptions(array $reviews): array
    {
        $present = array_unique(array_map(static fn(Review $r) => $r->state, $reviews));
        if (count($present) < 2) {
            return [];
        }
        $order = [
            Review::STATE_OPEN,
            Review::STATE_APPROVED,
            Review::STATE_DECLINED,
            Review::STATE_PUBLISHED,
            Review::STATE_CANCELLED,
        ];
        $options = [];
        foreach ($order as $state) {
            if (in_array($state, $present, true)) {
                $options[] = ['value' => $state, 'label' => $this->statusFilterLabel($state)];
            }
        }
        return $options;
    }

    /** Bare status label for the filter dropdown (no "scheduled" nuance). */
    private function statusFilterLabel(string $state): string
    {
        return match ($state) {
            Review::STATE_OPEN => Craft::t('craft-delta', TranslationKeys::REVIEW_IN_REVIEW),
            Review::STATE_APPROVED => Craft::t('craft-delta', TranslationKeys::APPROVED),
            Review::STATE_DECLINED => Craft::t('craft-delta', TranslationKeys::REVIEW_DECLINED),
            Review::STATE_CANCELLED => Craft::t('craft-delta', TranslationKeys::REVIEW_WITHDRAWN),
            Review::STATE_PUBLISHED => Craft::t('craft-delta', TranslationKeys::REVIEW_PUBLISHED),
            default => $state,
        };
    }

    /**
     * Batch-load canonical entry titles for a set of reviews in one query.
     *
     * @param list<Review> $reviews
     * @return array<int, string> canonicalEntryId => title
     */
    private function entryTitles(array $reviews): array
    {
        $ids = array_values(array_unique(array_map(static fn(Review $r) => $r->canonicalEntryId, $reviews)));
        if ($ids === []) {
            return [];
        }
        $titles = [];
        foreach (Entry::find()->id($ids)->status(null)->all() as $entry) {
            $titles[(int)$entry->id] = (string)$entry->title;
        }
        return $titles;
    }

    /** Stable workflow-state ordering for the Status column (locale-independent). */
    private function statusRank(Review $review): int
    {
        return match ($review->state) {
            Review::STATE_OPEN => 0,
            Review::STATE_APPROVED => 1,
            Review::STATE_PUBLISHED => 2,
            Review::STATE_DECLINED => 3,
            Review::STATE_CANCELLED => 4,
            default => 5,
        };
    }

    /**
     * One admin-table row for a review. Status + reviewer pills are pre-rendered
     * HTML (shown via column callbacks); `statusLabel` backs search, `statusRank`
     * backs the Status sort.
     *
     * @param array<int, string> $titles canonicalEntryId => title
     * @return array<string, mixed>
     */
    private function tableRow(Review $review, array $titles): array
    {
        $title = $titles[$review->canonicalEntryId] ?? ('#' . $review->canonicalEntryId);

        $pills = '';
        foreach ($review->reviewers as $reviewer) {
            $name = $reviewer->userName ?? ('#' . $reviewer->userId);
            $pills .= '<span class="delta-reviewer-pill delta-reviewer-pill--' . htmlspecialchars($reviewer->verdict) . '"'
                . ' title="' . htmlspecialchars($name) . '">' . htmlspecialchars($name) . '</span> ';
        }

        return [
            'id' => $review->id,
            'title' => $title,
            'url' => UrlHelper::cpUrl('delta-review', ['reviewId' => $review->id]),
            'statusCell' => '<span class="status ' . htmlspecialchars($review->statusColor()) . '"></span>' . htmlspecialchars($review->statusLabel()),
            'statusLabel' => $review->statusLabel(),
            'statusRank' => $this->statusRank($review),
            'round' => $review->round,
            'reviewers' => trim($pills),
        ];
    }

    /**
     * The dedicated review workspace: the diff for one review (canonical vs its
     * draft) plus the workflow apparatus, rendered as a full CP page rather than
     * inside the diff slideout.
     */
    public function actionReview(): Response
    {
        $this->requireCpRequest();

        $request = Craft::$app->getRequest();
        $siteIdRaw = $request->getParam('siteId');
        $siteId = $siteIdRaw !== null ? (int)$siteIdRaw : null;

        [$plugin, $review, $user] = $this->loadAuthenticatedReview((int)$request->getRequiredParam('reviewId'));
        $this->assertCanView($plugin, $review, $user);

        $canonical = $plugin->revision->getCanonical($review->canonicalEntryId, $siteId);
        if (!$canonical instanceof Entry) {
            throw new NotFoundHttpException(Craft::t('craft-delta', TranslationKeys::ENTRY_NOT_FOUND));
        }

        // Published reviews keep no draft (it's deleted on apply, FK SET NULLs
        // draftId) — there's nothing to diff, so render the closed-state page.
        $draft = $review->draftId !== null
            ? $plugin->revision->getDraftByDraftId($review->draftId, $canonical->id, $siteId)
            : null;

        $result = null;
        $otherSiteMap = [];
        if ($draft instanceof Entry) {
            // Canonical-relative order so atom-ids match the merge re-run at apply
            // time, exactly as actionCompare does in review mode.
            $result = $plugin->diff->compare($canonical, $draft);
            if ($review->draftId !== null) {
                $otherSiteMap = $plugin->diff->otherSitesWithChanges($review->canonicalEntryId, $review->draftId, $canonical->siteId);
            }
        }

        // Site switcher: current site + every other site the draft also changed.
        // Each carries its atom keys so the client can require all sites decided
        // before a multi-site apply.
        $reviewSites = [];
        if ($otherSiteMap !== [] && $review->draftId !== null) {
            $sites = Craft::$app->getSites();
            $reviewSites[] = [
                'siteId' => $canonical->siteId,
                'name' => $sites->getSiteById($canonical->siteId)?->name ?? ('#' . $canonical->siteId),
                'current' => true,
                'atoms' => $result !== null ? MergeService::collectAvailableAtoms($result) : [],
            ];
            foreach ($otherSiteMap as $sid => $name) {
                $canonicalForSite = $plugin->revision->getCanonical($review->canonicalEntryId, $sid);
                $draftForSite = $plugin->revision->getDraftByDraftId($review->draftId, $review->canonicalEntryId, $sid);
                $reviewSites[] = [
                    'siteId' => $sid,
                    'name' => $name,
                    'current' => false,
                    'atoms' => ($canonicalForSite instanceof Entry && $draftForSite instanceof Entry)
                        ? MergeService::collectAvailableAtoms($plugin->diff->compare($canonicalForSite, $draftForSite))
                        : [],
                ];
            }
        }

        $previewUrl = ($draft instanceof Entry && $plugin->getSettings()->enablePreview)
            ? $this->draftPreviewUrl($canonical, $draft, $user)
            : null;

        return $this->renderTemplate('craft-delta/review', [
            'title' => $canonical->title ?? ('#' . $review->canonicalEntryId),
            'review' => $review,
            'workflow' => $review,
            'result' => $result,
            // Honor the Review Mode kill-switch: no accept/reject/apply when off
            // (matches DiffController::actionCompare). With reviewMode false the
            // header stepper, atom actions, and auto-enter all drop out.
            'reviewMode' => $result !== null && $review->isActive() && $plugin->getSettings()->enableReviewMode,
            // Default the diff to changed-only (honoring the setting) so the page
            // isn't a wall of "no changes" rows; a toggle reveals unchanged fields.
            'showUnchanged' => $plugin->getSettings()->defaultShowUnchanged,
            'entryUrl' => $canonical->getCpEditUrl(),
            'draftEditUrl' => $draft instanceof Entry && $review->isActive() && $draft->canSave($user)
                ? $draft->getCpEditUrl()
                : null,
            'previewUrl' => $previewUrl,
            'canEditFields' => $draft instanceof Entry && $review->isActive() && !$review->isApproved() && $draft->canSave($user),
            'isReviewer' => $plugin->workflow->canReview($user, $review),
            'otherSiteChanges' => array_values($otherSiteMap),
            'reviewSites' => $reviewSites,
            'entryId' => $review->canonicalEntryId,
            'siteId' => $canonical->siteId,
            'sourceRef' => 'draft:' . $review->draftId,
            'canonicalUpdatedAt' => $canonical->dateUpdated?->format(\DateTimeInterface::ATOM),
            'sourceUpdatedAt' => $draft?->dateUpdated?->format(\DateTimeInterface::ATOM),
        ]);
    }

    /**
     * The input HTML of one field of the review draft, for the inline editor
     * on the review page. Only the site the page shows is editable.
     */
    public function actionEditFieldForm(): Response
    {
        [, , , $draft, $handle] = $this->resolveFieldEdit();
        $field = $this->editableField($draft, $handle);
        $view = Craft::$app->getView();

        $html = $view->namespaceInputs(function() use ($field, $draft, $handle) {
            if ($field === null) {
                return Html::textInput($handle, (string)$draft->$handle, ['id' => $handle, 'class' => 'text fullwidth']);
            }
            return $field->getInputHtml($draft->getFieldValue($handle), $draft);
        }, self::EDIT_NAMESPACE);

        return $this->asJson([
            'success' => true,
            'html' => $html,
            'headHtml' => $view->getHeadHtml(),
            'bodyHtml' => $view->getBodyHtml(),
            'namespace' => self::EDIT_NAMESPACE,
            'sourceUpdatedAt' => $draft->dateUpdated?->format(\DateTimeInterface::ATOM),
        ]);
    }

    /**
     * Save one field value on the review draft through Craft, so validation,
     * revisions, events and the approval reset run as for any draft save.
     */
    public function actionEditField(): Response
    {
        $this->requirePostRequest();
        [$plugin, $review, $canonical, $draft, $handle] = $this->resolveFieldEdit();
        $field = $this->editableField($draft, $handle);

        $sourceUpdatedAt = Craft::$app->getRequest()->getBodyParam('sourceUpdatedAt');
        $live = $draft->dateUpdated?->format(\DateTimeInterface::ATOM);
        if (is_string($sourceUpdatedAt) && $sourceUpdatedAt !== '' && $live !== null && $live !== $sourceUpdatedAt) {
            return $this->asJson([
                'success' => false,
                'errorCode' => 'conflict',
                'error' => Craft::t('craft-delta', TranslationKeys::FIELD_EDIT_CONFLICT),
                'fieldHtml' => $this->renderFieldDiff($plugin->diff->compare($canonical, $draft), $handle),
            ])->setStatusCode(409);
        }

        $posted = Craft::$app->getRequest()->getBodyParam(self::EDIT_NAMESPACE);
        $posted = is_array($posted) ? $posted : [];

        // Nothing to store when the editor was left unchanged (`refresh`), or for a
        // field with nested elements (Addresses, Matrix cards): those save through
        // their own requests and post no value, like in Craft's own entry form.
        // Either way the diff below is rendered again.
        $refreshOnly = (bool)Craft::$app->getRequest()->getBodyParam('refresh');
        if (!$refreshOnly && ($field === null || array_key_exists($handle, $posted))) {
            if ($field === null) {
                if (!is_string($posted[$handle] ?? null)) {
                    return $this->failure(TranslationKeys::FIELD_EDIT_FAILED);
                }
                $draft->$handle = $posted[$handle];
            } else {
                $draft->setFieldParamNamespace(self::EDIT_NAMESPACE);
                $draft->setFieldValueFromRequest($handle, $posted[$handle]);
            }

            // Drafts save in the essentials scenario, which accepts a blank title or
            // required field. Publishing would then fail, so hold the edited value
            // to the live rules now.
            $attribute = $field === null ? $handle : 'field:' . $handle;
            $draft->setScenario(Element::SCENARIO_LIVE);
            $valid = $draft->validate([$attribute]);
            $draft->setScenario(Element::SCENARIO_ESSENTIALS);
            if (!$valid || !Craft::$app->getElements()->saveElement($draft, true, false)) {
                return $this->asJson([
                    'success' => false,
                    'errorCode' => 'validation-failed',
                    'error' => implode(' ', $draft->getErrors($attribute)) ?: Craft::t('craft-delta', TranslationKeys::FIELD_EDIT_FAILED),
                ])->setStatusCode(422);
            }
        }

        $result = $plugin->diff->compare($canonical, $draft);

        return $this->asJson([
            'success' => true,
            'fieldHtml' => $this->renderFieldDiff($result, $handle),
            'statsHtml' => Craft::$app->getView()->renderTemplate('craft-delta/_review-stats', ['stats' => $result->getStats()], View::TEMPLATE_MODE_CP),
            'sourceUpdatedAt' => $draft->dateUpdated?->format(\DateTimeInterface::ATOM),
            'atoms' => MergeService::collectAvailableAtoms($result),
        ]);
    }

    /** @return array{0: Delta, 1: Review, 2: Entry, 3: Entry, 4: string} */
    private function resolveFieldEdit(): array
    {
        $this->requireAcceptsJson();
        $this->requireCpRequest();

        $request = Craft::$app->getRequest();
        [$plugin, $review, $user] = $this->loadAuthenticatedReview((int)$request->getRequiredParam('reviewId'));
        $this->assertCanView($plugin, $review, $user);
        $this->assertActiveReview($review);

        $siteId = (int)$request->getRequiredParam('siteId');
        $canonical = $plugin->revision->getCanonical($review->canonicalEntryId, $siteId);
        $draft = $review->draftId !== null
            ? $plugin->revision->getDraftByDraftId($review->draftId, $review->canonicalEntryId, $siteId)
            : null;
        if (!$canonical instanceof Entry || !$draft instanceof Entry) {
            throw new NotFoundHttpException(Craft::t('craft-delta', TranslationKeys::ENTRY_NOT_FOUND));
        }
        if (!$draft->canSave($user)) {
            throw new ForbiddenHttpException(Craft::t('craft-delta', TranslationKeys::NOT_AUTHORIZED));
        }

        return [$plugin, $review, $canonical, $draft, (string)$request->getRequiredParam('fieldHandle')];
    }

    /** The custom field for a handle, or null for the title and slug. */
    private function editableField(Entry $draft, string $handle): ?FieldInterface
    {
        if (in_array($handle, ['title', 'slug'], true)) {
            return null;
        }
        $field = $draft->getFieldLayout()?->getFieldByHandle($handle);
        if ($field === null) {
            throw new ForbiddenHttpException(Craft::t('craft-delta', TranslationKeys::FIELD_EDIT_UNSUPPORTED));
        }
        return $field;
    }

    private function renderFieldDiff(DiffResult $result, string $handle): string
    {
        $fieldDiff = array_find($result->fieldDiffs, fn(FieldDiff $fd) => $fd->fieldHandle === $handle);
        if ($fieldDiff === null) {
            return '';
        }

        return Craft::$app->getView()->renderTemplate('craft-delta/_field-diff', [
            'diff' => $fieldDiff,
            'reviewMode' => true,
            'canEditFields' => true,
        ], View::TEMPLATE_MODE_CP);
    }

    /**
     * A tokenized front-end URL that renders the DRAFT (not the live canonical),
     * for the side-by-side review preview — null when the section has no URLs.
     * The token is minted directly because PreviewController::actionPreview only
     * requires a valid token, not the session authorization that minting through
     * the CP's preview/create-token action would.
     */
    private function draftPreviewUrl(Entry $canonical, Entry $draft, User $user): ?string
    {
        $base = $draft->getUrl();
        if ($base === null) {
            return null;
        }

        $token = Craft::$app->getTokens()->createPreviewToken([
            'preview/preview', [
                'elementType' => Entry::class,
                'canonicalId' => $canonical->id,
                'siteId' => $canonical->siteId,
                'draftId' => $draft->draftId,
                'revisionId' => null,
                'userId' => $user->id,
            ],
        ]);

        return $token !== false ? UrlHelper::urlWithToken($base, $token) : null;
    }

    public function actionSubmit(): Response
    {
        $this->requireAcceptsJson();
        $this->requireCpRequest();
        $this->requirePostRequest();

        $request = Craft::$app->getRequest();
        $reviewerIds = (array)$request->getBodyParam('reviewerIds', []);
        if (count($reviewerIds) > Limits::REVIEWER_IDS_MAX) {
            return $this->failure(TranslationKeys::FAILED_SUBMIT_FOR_REVIEW);
        }

        $draft = Delta::getInstance()->revision->getDraftByDraftId((int)$request->getRequiredBodyParam('draftId'));
        if (!$draft instanceof Entry || !$draft->getIsDraft()) {
            throw new NotFoundHttpException(Craft::t('craft-delta', TranslationKeys::DRAFT_NOT_FOUND));
        }

        $user = Craft::$app->getUser()->getIdentity();
        $plugin = Delta::getInstance();
        if (!$user || !$plugin->workflow->canSubmit($user, $draft)) {
            throw new ForbiddenHttpException(Craft::t('craft-delta', TranslationKeys::NO_PERMISSION_SUBMIT_SECTION));
        }

        try {
            $review = $plugin->workflow->submit($draft, array_map('intval', $reviewerIds), $user);
        } catch (InvalidArgumentException) {
            return $this->failure(TranslationKeys::FAILED_SUBMIT_FOR_REVIEW);
        }

        // Return the confirmation message + status so the client shows a notice
        // and swaps the sidebar button for the status pill in place — no reload,
        // which would immediately wipe the notice.
        return $this->asJson([
            'success' => true,
            'review' => [
                'id' => $review->id,
                'state' => $review->state,
                'statusLabel' => $review->statusLabel(),
            ],
            'message' => Craft::t('craft-delta', TranslationKeys::WORKFLOW_DONE_SUBMITTED),
        ]);
    }

    public function actionApprove(): Response
    {
        [$plugin, $review, $user] = $this->resolveReview();
        return $this->asJson(['success' => true, 'review' => $this->reviewPayload($plugin->workflow->approve($review, $user))]);
    }

    public function actionDecline(): Response
    {
        return $this->verdictResponse(fn($p, $r, $u, $note) => $p->workflow->decline($r, $u, $note));
    }

    public function actionWithdraw(): Response
    {
        [$plugin, $review, $user] = $this->resolveReview();
        return $this->asJson(['success' => true, 'review' => $this->reviewPayload($plugin->workflow->withdraw($review, $user))]);
    }

    public function actionPublish(): Response
    {
        [$plugin, $review, $user] = $this->resolveReview();

        // Publishing applies the review to the canonical entry, so it requires
        // the dedicated apply permission — same gate as the granular apply path
        // (DiffController::actionApply). Native save rights alone aren't enough.
        if (!$user->can(Permissions::APPLY)) {
            throw new ForbiddenHttpException(Craft::t('craft-delta', TranslationKeys::NO_PERMISSION_APPLY_REVIEW));
        }

        $canonical = Craft::$app->getEntries()->getEntryById($review->canonicalEntryId);
        if ($canonical === null) {
            throw new NotFoundHttpException(Craft::t('craft-delta', TranslationKeys::ENTRY_NOT_FOUND));
        }
        if (!$canonical->canSave($user)) {
            throw new ForbiddenHttpException(Craft::t('craft-delta', TranslationKeys::NO_PERMISSION_PUBLISH));
        }

        $scheduledForRaw = Craft::$app->getRequest()->getBodyParam('scheduledFor');
        $scheduledFor = null;
        if ($scheduledForRaw !== null && $scheduledForRaw !== '') {
            $scheduledFor = DateTimeHelper::toDateTime($scheduledForRaw);
            if ($scheduledFor === false) {
                return $this->failure(TranslationKeys::SCHEDULE_FAILED);
            }
        }

        $plugin->workflow->publish($review, $scheduledFor, $user);
        return $this->asJson([
            'success' => true,
            'redirectUrl' => $canonical->getCpEditUrl() ?? UrlHelper::cpUrl("entries/{$review->canonicalEntryId}"),
        ]);
    }

    public function actionAssignees(): Response
    {
        $this->requireAcceptsJson();
        $this->requireCpRequest();

        $user = Craft::$app->getUser()->getIdentity();
        if (!$user || !$user->can(Permissions::SUBMIT)) {
            throw new ForbiddenHttpException(Craft::t('craft-delta', TranslationKeys::NOT_AUTHORIZED));
        }

        $plugin = Delta::getInstance();

        return $this->asJson([
            'success' => true,
            'assignees' => array_map(
                static fn(User $u) => ['id' => $u->id, 'name' => UserName::of($u)],
                $plugin->workflow->getEligibleAssignees(Craft::$app->getRequest()->getRequiredParam('sectionUid'), $user->id),
            ),
            // Raw setting: the client only checks it if it is in the eligible list above.
            'defaultId' => $plugin->getSettings()->defaultReviewerId,
        ]);
    }

    public function actionComment(): Response
    {
        [$plugin, $review, $user] = $this->resolveReview();
        $this->assertCanView($plugin, $review, $user);
        $this->assertActiveReview($review);

        $request = Craft::$app->getRequest();
        $atomId = $request->getBodyParam('atomId');
        $parentRaw = $request->getBodyParam('parentId');

        try {
            $comment = $plugin->reviewComment->addComment(
                $review,
                $user,
                (string)$request->getBodyParam('body', ''),
                is_string($atomId) && $atomId !== '' ? $atomId : null,
                $parentRaw !== null && $parentRaw !== '' ? (int)$parentRaw : null,
            );
        } catch (InvalidArgumentException) {
            return $this->failure(TranslationKeys::WORKFLOW_COMMENT_FAILED);
        }

        $this->notifyOfComment($plugin, $review, $user, $comment);

        return $this->asJson(['success' => true, 'comment' => $this->commentPayload($comment)]);
    }

    /** At most one comment email per recipient per review per this many seconds. */
    private const COMMENT_NOTIFY_COOLDOWN = 300;

    private function notifyOfComment(Delta $plugin, Review $review, User $commenter, ReviewComment $comment): void
    {
        $entry = ($review->draftId !== null ? $plugin->revision->getDraftByDraftId($review->draftId) : null)
            ?? Craft::$app->getEntries()->getEntryById($review->canonicalEntryId);
        if (!$entry instanceof Entry) {
            return;
        }

        // Author's comment → tell the reviewers; a reviewer's → tell the author.
        $recipientIds = (int)$commenter->id === (int)$review->submittedBy
            ? array_map(static fn(ReviewReviewer $r) => $r->userId, $review->reviewers)
            : [$review->submittedBy];

        $commenterName = UserName::of($commenter);
        $cache = Craft::$app->getCache();

        foreach (array_values(array_unique($recipientIds)) as $recipientId) {
            if ($recipientId === (int)$commenter->id) {
                continue;
            }
            // Debounce: one alert per recipient per review per cooldown window —
            // they open the review and read the whole thread, so a burst of
            // comments shouldn't be a burst of emails.
            $cacheKey = "craftdelta:comment-notified:{$review->id}:{$recipientId}";
            if ($cache->exists($cacheKey)) {
                continue;
            }
            $recipient = Craft::$app->getUsers()->getUserById($recipientId);
            if ($recipient === null) {
                continue;
            }
            $plugin->email->sendCommentNotification($review, $entry, $recipient, $commenterName, $comment->body);
            $cache->set($cacheKey, true, self::COMMENT_NOTIFY_COOLDOWN);
        }
    }

    public function actionResolveComment(): Response
    {
        $this->requireAcceptsJson();
        $this->requireCpRequest();
        $this->requirePostRequest();

        $commentId = (int)Craft::$app->getRequest()->getRequiredBodyParam('commentId');
        $plugin = Delta::getInstance();
        $comment = $plugin->reviewComment->getById($commentId)
            ?? throw new NotFoundHttpException(Craft::t('craft-delta', TranslationKeys::WORKFLOW_NOT_FOUND));

        [$plugin, $review, $user] = $this->loadAuthenticatedReview($comment->reviewId);
        $this->assertCanResolveComment($plugin, $review, $user);

        return $this->asJson([
            'success' => true,
            'comment' => $this->commentPayload($plugin->reviewComment->resolveComment($commentId, (bool)Craft::$app->getRequest()->getBodyParam('resolved', true))),
        ]);
    }

    public function actionThread(): Response
    {
        $this->requireAcceptsJson();
        $this->requireCpRequest();

        [$plugin, $review, $user] = $this->loadAuthenticatedReview((int)Craft::$app->getRequest()->getRequiredParam('reviewId'));
        $this->assertCanView($plugin, $review, $user);

        return $this->asJson([
            'success' => true,
            'comments' => array_map([$this, 'commentPayload'], $plugin->reviewComment->commentsForReview($review->id, $this->liveAtomKeys($plugin, $review))),
        ]);
    }

    private function verdictResponse(callable $handler): Response
    {
        [$plugin, $review, $user] = $this->resolveReview();
        try {
            $note = $this->noteParam();
        } catch (InvalidArgumentException) {
            return $this->failure(TranslationKeys::WORKFLOW_ACTION_FAILED);
        }
        return $this->asJson(['success' => true, 'review' => $this->reviewPayload($handler($plugin, $review, $user, $note))]);
    }

    private function assertCanView(Delta $plugin, Review $review, User $user): void
    {
        if (!$plugin->workflow->canReview($user, $review) && !$plugin->workflow->canActAsAuthor($user, $review)) {
            throw new ForbiddenHttpException(Craft::t('craft-delta', TranslationKeys::NOT_AUTHORIZED));
        }
    }

    private function assertCanResolveComment(Delta $plugin, Review $review, User $user): void
    {
        if (!$plugin->workflow->canReview($user, $review)) {
            throw new ForbiddenHttpException(Craft::t('craft-delta', TranslationKeys::NOT_REVIEWER_FOR_DRAFT));
        }
    }

    private function assertActiveReview(Review $review): void
    {
        if (!$review->isActive()) {
            throw new ForbiddenHttpException(Craft::t('craft-delta', TranslationKeys::REVIEW_NO_LONGER_OPEN));
        }
    }

    /** @return string[]|null */
    private function liveAtomKeys(Delta $plugin, Review $review): ?array
    {
        if ($review->draftId === null) {
            return null;
        }
        $canonical = Craft::$app->getEntries()->getEntryById($review->canonicalEntryId);
        $draft = $plugin->revision->getDraftByDraftId($review->draftId);
        if (!$canonical instanceof Entry || !$draft instanceof Entry) {
            return null;
        }
        return MergeService::collectAvailableAtoms($plugin->diff->compare($canonical, $draft));
    }

    /** @return CommentJsonPayload */
    private function commentPayload(ReviewComment $c): array
    {
        return [...$this->commentFields($c), 'replies' => array_map($this->commentReplyPayload(...), $c->replies)];
    }

    /** @return CommentJsonReply */
    private function commentReplyPayload(ReviewComment $c): array
    {
        return [...$this->commentFields($c), 'replies' => []];
    }

    /** @return CommentJsonFields */
    private function commentFields(ReviewComment $c): array
    {
        return [
            'id' => $c->id,
            'body' => $c->body,
            'authorName' => $c->authorName,
            'anchorType' => CommentAnchorType::from($c->anchorType)->value,
            'fieldHandle' => $c->fieldHandle,
            'blockUid' => $c->blockUid,
            'atomId' => $c->atomId,
            'resolved' => $c->resolved,
            'outdated' => $c->outdated,
            'round' => $c->round,
            'parentId' => $c->parentId,
            'dateCreated' => $c->dateCreated?->format(\DateTimeInterface::ATOM),
        ];
    }

    /** @return AuthenticatedReviewTuple */
    private function loadAuthenticatedReview(int $reviewId): array
    {
        $plugin = Delta::getInstance();
        $review = $plugin->workflow->getById($reviewId)
            ?? throw new NotFoundHttpException(Craft::t('craft-delta', TranslationKeys::WORKFLOW_NOT_FOUND));
        $user = Craft::$app->getUser()->getIdentity()
            ?? throw new ForbiddenHttpException(Craft::t('craft-delta', TranslationKeys::NOT_AUTHORIZED));
        return [$plugin, $review, $user];
    }

    /** @return AuthenticatedReviewTuple */
    private function resolveReview(): array
    {
        $this->requireAcceptsJson();
        $this->requireCpRequest();
        $this->requirePostRequest();
        return $this->loadAuthenticatedReview((int)Craft::$app->getRequest()->getRequiredBodyParam('reviewId'));
    }

    private function noteParam(): ?string
    {
        $note = Craft::$app->getRequest()->getBodyParam('note');
        if (!is_string($note) || $note === '') {
            return null;
        }
        $note = PlainText::normalize(trim($note));
        if ($note === null) {
            return null;
        }
        if (mb_strlen($note) > Limits::WORKFLOW_NOTE_MAX) {
            throw new InvalidArgumentException('Note is too long.');
        }
        return $note;
    }

    /** @return ReviewSummaryPayload */
    private function reviewPayload(Review $review): array
    {
        return ['id' => $review->id, 'state' => $review->state, 'round' => $review->round];
    }

    private function failure(string $messageKey): Response
    {
        return $this->asJson(['success' => false, 'error' => Craft::t('craft-delta', $messageKey)])->setStatusCode(422);
    }
}
