<?php

namespace App\Http\Services;

use App\Http\Services\SocialPublishing\FacebookPagePublisher;
use App\Http\Services\SocialPublishing\InstagramBusinessPublisher;
use App\Jobs\PublishSocialPostJob;
use App\Models\SocialMediaAccount;
use App\Models\SocialPost;
use App\Models\SocialPostItem;
use App\Models\SocialPostPublication;
use App\Models\SocialPostStatusLog;
use App\Models\SocialPostTemplate;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SocialMediaStudioService
{
    public function listPosts(array $filters = []): LengthAwarePaginator
    {
        $query = SocialPost::query()
            ->with([
                'template:id,name,code,format,aspect_ratio,width,height',
                'creator:id,name,email',
                'submitter:id,name,email',
                'approver:id,name,email',
                'rejector:id,name,email',
                'canceller:id,name,email',
                'publications.account:id,platform,account_name,external_account_id,status',
            ])
            ->withCount(['items', 'publications']);

        if (($filters['sort'] ?? null) === 'scheduled_asc') {
            $query->orderBy('scheduled_at_utc')->orderByDesc('id');
        } else {
            $query->orderByDesc('id');
        }

        if (!empty($filters['status']) && in_array($filters['status'], SocialPost::STATUSES, true)) {
            $query->where('status', $filters['status']);
        }

        if (!empty($filters['format']) && in_array($filters['format'], SocialPost::FORMATS, true)) {
            $query->where('format', $filters['format']);
        }

        if (!empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where('title', 'like', "%{$search}%");
        }

        $perPage = min(max((int) ($filters['per_page'] ?? 15), 1), 100);

        return $query->paginate($perPage);
    }

    public function getPost(int $id): SocialPost
    {
        return SocialPost::with([
            'template',
            'creator:id,name,email',
            'submitter:id,name,email',
            'approver:id,name,email',
            'rejector:id,name,email',
            'canceller:id,name,email',
            'items',
            'publications.account',
            'statusLogs.actor:id,name,email',
        ])->findOrFail($id);
    }

    public function listTemplates(bool $includeInactive = false): Collection
    {
        return SocialPostTemplate::query()
            ->when(!$includeInactive, fn ($q) => $q->where('is_active', true))
            ->orderBy('id')
            ->get();
    }

    public function getTemplate(int $id): SocialPostTemplate
    {
        return SocialPostTemplate::where('is_active', true)->findOrFail($id);
    }

    public function templateValidationRules(?int $ignoreId = null): array
    {
        $requiredOrSometimes = $ignoreId ? 'sometimes' : 'required';

        return [
            'name' => [$requiredOrSometimes, 'string', 'max:120'],
            'code' => [
                'nullable',
                'string',
                'max:64',
                Rule::unique('social_post_templates', 'code')->ignore($ignoreId),
            ],
            'format' => [$requiredOrSometimes, Rule::in(SocialPostTemplate::FORMATS)],
            'aspect_ratio' => [$requiredOrSometimes, 'string', 'max:16'],
            'width' => [$requiredOrSometimes, 'integer', 'min:320', 'max:4096'],
            'height' => [$requiredOrSometimes, 'integer', 'min:320', 'max:4096'],
            'theme_config' => ['nullable', 'array'],
            'theme_config.background_image_url' => ['nullable', 'url', 'max:500'],
            'theme_config.background_s3_key' => ['nullable', 'string', 'max:500'],
            'theme_config.backgroundColor' => ['nullable', 'string', 'max:32'],
            'theme_config.accentColor' => ['nullable', 'string', 'max:32'],
            'theme_config.textColor' => ['nullable', 'string', 'max:32'],
            'theme_config.mutedColor' => ['nullable', 'string', 'max:32'],
            'theme_config.cardColor' => ['nullable', 'string', 'max:32'],
            'theme_config.paddingTop' => ['nullable', 'integer', 'min:0', 'max:600'],
            'theme_config.paddingRight' => ['nullable', 'integer', 'min:0', 'max:600'],
            'theme_config.paddingBottom' => ['nullable', 'integer', 'min:0', 'max:600'],
            'theme_config.paddingLeft' => ['nullable', 'integer', 'min:0', 'max:600'],
            'theme_config.showHeader' => ['nullable', 'boolean'],
            'theme_config.showFooter' => ['nullable', 'boolean'],
            'theme_config.showTopic' => ['nullable', 'boolean'],
            'layout_schema' => ['nullable', 'array'],
            'layout_schema.attributes' => ['nullable', 'array', 'max:20'],
            'layout_schema.attributes.*.key' => ['required_with:layout_schema.attributes', 'string', 'max:48'],
            'layout_schema.attributes.*.label' => ['nullable', 'string', 'max:64'],
            'layout_schema.attributes.*.enabled' => ['required_with:layout_schema.attributes', 'boolean'],
            'layout_schema.attributes.*.x' => ['required_with:layout_schema.attributes', 'numeric', 'min:0', 'max:100'],
            'layout_schema.attributes.*.y' => ['required_with:layout_schema.attributes', 'numeric', 'min:0', 'max:100'],
            'layout_schema.attributes.*.width' => ['nullable', 'numeric', 'min:5', 'max:100'],
            'layout_schema.attributes.*.fontSize' => ['nullable', 'integer', 'min:12', 'max:64'],
            'layout_schema.attributes.*.fontFamily' => ['nullable', 'string', 'max:120'],
            'layout_schema.attributes.*.fontStyle' => ['nullable', 'string', 'in:normal,medium,semibold,bold,extrabold,italic,bold_italic,uppercase,underline'],
            'layout_schema.attributes.*.align' => ['nullable', 'string', 'in:left,center,right,justify'],
            'layout_schema.attributes.*.style' => ['nullable', 'string', 'in:pill,text'],
            'layout_schema.attributes.*.textColor' => ['nullable', 'string', 'max:32'],
            'layout_schema.attributes.*.bgColor' => ['nullable', 'string', 'max:32'],
            'layout_schema.questionBox' => ['nullable', 'array'],
            'layout_schema.questionBox.enabled' => ['required_with:layout_schema.questionBox', 'boolean'],
            'layout_schema.questionBox.x' => ['required_with:layout_schema.questionBox', 'numeric', 'min:0', 'max:100'],
            'layout_schema.questionBox.y' => ['required_with:layout_schema.questionBox', 'numeric', 'min:0', 'max:100'],
            'layout_schema.questionBox.width' => ['required_with:layout_schema.questionBox', 'numeric', 'min:15', 'max:100'],
            'layout_schema.questionBox.fontSize' => ['nullable', 'integer', 'min:14', 'max:64'],
            'layout_schema.questionBox.fontFamily' => ['nullable', 'string', 'max:120'],
            'layout_schema.questionBox.fontStyle' => ['nullable', 'string', 'in:normal,medium,semibold,bold,extrabold,italic,bold_italic,uppercase,underline'],
            'layout_schema.questionBox.align' => ['nullable', 'string', 'in:left,center,right,justify'],
            'layout_schema.optionsBox' => ['nullable', 'array'],
            'layout_schema.optionsBox.enabled' => ['required_with:layout_schema.optionsBox', 'boolean'],
            'layout_schema.optionsBox.x' => ['required_with:layout_schema.optionsBox', 'numeric', 'min:0', 'max:100'],
            'layout_schema.optionsBox.y' => ['required_with:layout_schema.optionsBox', 'numeric', 'min:0', 'max:100'],
            'layout_schema.optionsBox.width' => ['required_with:layout_schema.optionsBox', 'numeric', 'min:15', 'max:100'],
            'layout_schema.optionsBox.fontSize' => ['nullable', 'integer', 'min:14', 'max:64'],
            'layout_schema.optionsBox.fontFamily' => ['nullable', 'string', 'max:120'],
            'layout_schema.optionsBox.fontStyle' => ['nullable', 'string', 'in:normal,medium,semibold,bold,extrabold,italic,bold_italic,uppercase,underline'],
            'layout_schema.optionsBox.align' => ['nullable', 'string', 'in:left,center,right,justify'],
            'layout_schema.optionsBox.columns' => ['nullable', 'string', 'in:auto,1,2'],
            'layout_schema.optionsBox.stackBelowQuestion' => ['nullable', 'boolean'],
            'layout_schema.optionsBox.stackGap' => ['nullable', 'integer', 'min:0', 'max:120'],
            'layout_schema.textBoxes' => ['nullable', 'array', 'max:10'],
            'layout_schema.textBoxes.*.id' => ['required_with:layout_schema.textBoxes', 'string', 'max:64'],
            'layout_schema.textBoxes.*.text' => ['required_with:layout_schema.textBoxes', 'string', 'max:1000'],
            'layout_schema.textBoxes.*.x' => ['required_with:layout_schema.textBoxes', 'numeric', 'min:0', 'max:100'],
            'layout_schema.textBoxes.*.y' => ['required_with:layout_schema.textBoxes', 'numeric', 'min:0', 'max:100'],
            'layout_schema.textBoxes.*.width' => ['required_with:layout_schema.textBoxes', 'numeric', 'min:10', 'max:100'],
            'layout_schema.textBoxes.*.fontSize' => ['nullable', 'integer', 'min:12', 'max:72'],
            'layout_schema.textBoxes.*.fontFamily' => ['nullable', 'string', 'max:120'],
            'layout_schema.textBoxes.*.fontStyle' => ['nullable', 'string', 'in:normal,medium,semibold,bold,extrabold,italic,bold_italic,uppercase,underline'],
            'layout_schema.textBoxes.*.style' => ['nullable', 'string', 'in:pill,text'],
            'layout_schema.textBoxes.*.align' => ['nullable', 'string', 'in:left,center,right,justify'],
            'layout_schema.textBoxes.*.textColor' => ['nullable', 'string', 'max:32'],
            'layout_schema.textBoxes.*.bgColor' => ['nullable', 'string', 'max:32'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function createTemplate(array $data): SocialPostTemplate
    {
        $code = !empty($data['code'])
            ? Str::slug($data['code'], '_')
            : Str::slug($data['name'], '_') . '_' . strtolower(Str::random(4));

        if (SocialPostTemplate::where('code', $code)->exists()) {
            $code .= '_' . strtolower(Str::random(4));
        }

        return SocialPostTemplate::create([
            'name' => trim($data['name']),
            'code' => substr($code, 0, 64),
            'format' => $data['format'],
            'aspect_ratio' => trim($data['aspect_ratio']),
            'width' => (int) $data['width'],
            'height' => (int) $data['height'],
            'theme_config' => $data['theme_config'] ?? [],
            'layout_schema' => $data['layout_schema'] ?? [],
            'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
        ]);
    }

    public function updateTemplate(int $id, array $data): SocialPostTemplate
    {
        $template = SocialPostTemplate::findOrFail($id);

        $updates = [];
        foreach (['name', 'format', 'aspect_ratio'] as $field) {
            if (array_key_exists($field, $data)) {
                $updates[$field] = trim((string) $data[$field]);
            }
        }
        if (!empty($data['code'])) {
            $updates['code'] = substr(Str::slug($data['code'], '_'), 0, 64);
        }
        if (array_key_exists('width', $data)) {
            $updates['width'] = (int) $data['width'];
        }
        if (array_key_exists('height', $data)) {
            $updates['height'] = (int) $data['height'];
        }
        if (array_key_exists('theme_config', $data)) {
            $updates['theme_config'] = array_merge($template->theme_config ?? [], $data['theme_config'] ?? []);
        }
        if (array_key_exists('layout_schema', $data)) {
            $updates['layout_schema'] = array_merge($template->layout_schema ?? [], $data['layout_schema'] ?? []);
        }
        if (array_key_exists('is_active', $data)) {
            $updates['is_active'] = (bool) $data['is_active'];
        }

        $template->update($updates);

        return $template->fresh();
    }

    public function toggleTemplate(int $id): SocialPostTemplate
    {
        $template = SocialPostTemplate::findOrFail($id);
        $template->is_active = !$template->is_active;
        $template->save();

        return $template;
    }

    public function getQuestionFilters(): array
    {
        $boards = Schema::hasTable('curriculum_board_tbl')
            ? DB::table('curriculum_board_tbl')->where('activate', 1)->orderBy('name')->get(['id', 'name'])
            : collect();
        $classes = Schema::hasTable('class_tbl')
            ? DB::table('class_tbl')->where('activate', 1)->orderBy('id')->get(['id', 'class_name', 'class_name_um'])
            : collect();
        $subjects = Schema::hasTable('subject_tbl')
            ? DB::table('subject_tbl')->where('activate', 1)->orderBy('subject_name')->get(['id', 'subject_name', 'subject_name_um'])
            : collect();
        $books = Schema::hasTable('book_tbl')
            ? DB::table('book_tbl')->where('activate', 1)->orderBy('book_name')->get(['id', 'book_name', 'class_id', 'subject_id', 'curriculum_board_id'])
            : collect();
        $units = Schema::hasTable('book_unit_tbl')
            ? DB::table('book_unit_tbl')->where('activate', 1)->orderBy('unit_no')->orderBy('id')->get(['id', 'unit_name', 'unit_no', 'book_id'])
            : collect();
        $topics = Schema::hasTable('book_unit_topic_tbl')
            ? DB::table('book_unit_topic_tbl')->where('activate', 1)->orderBy('topic_no')->orderBy('id')->get(['id', 'topic_name', 'topic_name_um', 'unit_id'])
            : collect();
        $sloTopics = Schema::hasTable('slo_topic_tbl')
            ? DB::table('slo_topic_tbl')->where('activate', 1)->orderBy('sort_order')->orderBy('id')->get(['id', 'class_id', 'slo_code', 'slo_title', 'slo_title_um'])
            : collect();
        $presentationTypes = Schema::hasTable('question_presentation_type_tbl')
            ? DB::table('question_presentation_type_tbl')->where('activate', 1)->orderBy('sort_order')->orderBy('id')->get(['id', 'type_name', 'code', 'allows_multiple_mcqs'])
            : collect();

        return [
            'boards' => $boards,
            'classes' => $classes,
            'subjects' => $subjects,
            'books' => $books,
            'units' => $units,
            'topics' => $topics,
            'slo_topics' => $sloTopics,
            'presentation_types' => $presentationTypes,
            'difficulties' => [1, 2, 3, 4, 5],
        ];
    }

    public function listQuestions(array $filters = []): LengthAwarePaginator
    {
        $hasBoards = Schema::hasTable('curriculum_board_tbl');
        $hasSlo = Schema::hasTable('slo_topic_tbl') && Schema::hasColumn('exam_question_tbl', 'slo_topic_id');
        $hasSloCog = $hasSlo && Schema::hasColumn('slo_topic_tbl', 'cognitive_level');
        $hasPresTypes = Schema::hasTable('question_presentation_type_tbl');
        $hasScenarioGroups = Schema::hasTable('question_scenario_groups_tbl');
        $hasCogDomain = Schema::hasTable('cognitive_domain_tbl') && Schema::hasColumn('exam_question_tbl', 'cognitive_domain');

        $query = DB::table('exam_question_tbl as q')
            ->leftJoin('book_unit_topic_tbl as topics', 'q.topic_id', '=', 'topics.id')
            ->leftJoin('book_unit_tbl as units', function ($join) {
                $join->on(DB::raw('COALESCE(q.unit_id, topics.unit_id)'), '=', 'units.id');
            })
            ->leftJoin('book_tbl as books', function ($join) {
                $join->on(DB::raw('COALESCE(q.book_id, units.book_id)'), '=', 'books.id');
            })
            ->leftJoin('class_tbl as classes', 'books.class_id', '=', 'classes.id')
            ->leftJoin('subject_tbl as subjects', 'books.subject_id', '=', 'subjects.id');

        if ($hasBoards) {
            $query->leftJoin('curriculum_board_tbl as boards', 'books.curriculum_board_id', '=', 'boards.id');
        }
        if ($hasCogDomain) {
            $query->leftJoin('cognitive_domain_tbl as cog', 'q.cognitive_domain', '=', 'cog.id');
        }
        if ($hasPresTypes) {
            $query->leftJoin('question_presentation_type_tbl as ptypes', 'q.question_presentation_type_id', '=', 'ptypes.id');
        }
        if ($hasScenarioGroups) {
            $query->leftJoin('question_scenario_groups_tbl as sgroups', 'q.scenario_group_id', '=', 'sgroups.id');
        }
        if ($hasSlo) {
            $query->leftJoin('slo_topic_tbl as slo', 'q.slo_topic_id', '=', 'slo.id');
        }

        $selects = [
            'q.id',
            'q.question',
            'q.question_um',
            'q.explanation',
            'q.explanation_um',
            'q.is_mcq',
            'q.has_diagram',
            'q.difficulty',
            'q.marks',
            'q.status',
            'q.activate',
            'q.topic_id',
            'topics.topic_name',
            'topics.topic_name_um',
            DB::raw('COALESCE(q.unit_id, topics.unit_id) as unit_id'),
            'units.unit_name',
            DB::raw('COALESCE(q.book_id, units.book_id) as book_id'),
            'books.book_name',
            'books.class_id',
            'classes.class_name',
            'classes.class_name_um',
            'books.subject_id',
            'subjects.subject_name',
            'subjects.subject_name_um',
            'books.curriculum_board_id',
            $hasBoards ? 'boards.name as board_name' : DB::raw('NULL as board_name'),
            'q.question_presentation_type_id',
            $hasPresTypes ? 'ptypes.type_name as presentation_type_name' : DB::raw('NULL as presentation_type_name'),
            $hasPresTypes ? 'ptypes.code as presentation_type_code' : DB::raw('NULL as presentation_type_code'),
            $hasPresTypes ? 'ptypes.allows_multiple_mcqs as allows_multiple_mcqs' : DB::raw('0 as allows_multiple_mcqs'),
            'q.scenario_group_id',
            'q.scenario_question_order',
            $hasScenarioGroups ? 'sgroups.title as scenario_title' : DB::raw('NULL as scenario_title'),
            $hasScenarioGroups ? 'sgroups.scenario_text' : DB::raw('NULL as scenario_text'),
            $hasScenarioGroups ? 'sgroups.scenario_text_um' : DB::raw('NULL as scenario_text_um'),
            $hasScenarioGroups ? 'sgroups.scenario_image' : DB::raw('NULL as scenario_image'),
            $hasSlo ? 'q.slo_topic_id' : DB::raw('NULL as slo_topic_id'),
            $hasSlo ? 'slo.slo_code' : DB::raw('NULL as slo_code'),
            $hasSlo ? 'slo.slo_title' : DB::raw('NULL as slo_title'),
            $hasSloCog ? 'slo.cognitive_level as slo_cognitive_level' : DB::raw('NULL as slo_cognitive_level'),
            $hasCogDomain ? 'cog.name as cognitive_domain_name' : DB::raw('NULL as cognitive_domain_name'),
            $hasCogDomain ? 'cog.short as cognitive_domain_short' : DB::raw('NULL as cognitive_domain_short'),
        ];

        $query->select($selects)
            ->where('q.activate', 1)
            ->where('q.is_mcq', 1);

        if (!empty($filters['search']) && is_numeric(trim((string) $filters['search']))) {
            $query->orderByRaw('CASE WHEN q.id = ? THEN 0 ELSE 1 END', [(int) trim((string) $filters['search'])]);
        }
        $query->orderByDesc('q.id');

        if (!empty($filters['curriculum_board_id'])) {
            $query->where('books.curriculum_board_id', (int) $filters['curriculum_board_id']);
        }
        if (!empty($filters['class_id'])) {
            $query->where('books.class_id', (int) $filters['class_id']);
        }
        if (!empty($filters['subject_id'])) {
            $query->where('books.subject_id', (int) $filters['subject_id']);
        }
        if (!empty($filters['book_id'])) {
            $query->where(DB::raw('COALESCE(q.book_id, units.book_id)'), (int) $filters['book_id']);
        }
        if (!empty($filters['unit_id'])) {
            $query->where(DB::raw('COALESCE(q.unit_id, topics.unit_id)'), (int) $filters['unit_id']);
        }
        if (!empty($filters['topic_id'])) {
            $query->where('q.topic_id', (int) $filters['topic_id']);
        }
        if ($hasSlo && !empty($filters['slo_topic_id'])) {
            $query->where('q.slo_topic_id', (int) $filters['slo_topic_id']);
        }
        if (array_key_exists('question_presentation_type_id', $filters) && $filters['question_presentation_type_id'] !== null && $filters['question_presentation_type_id'] !== '') {
            if ($filters['question_presentation_type_id'] === 'straight') {
                $query->where(function ($sub) use ($hasPresTypes) {
                    $sub->whereNull('q.question_presentation_type_id');
                    if ($hasPresTypes) {
                        $sub->orWhere('ptypes.allows_multiple_mcqs', 0);
                    }
                });
            } elseif ($filters['question_presentation_type_id'] === 'scenario') {
                $query->where(function ($sub) use ($hasPresTypes) {
                    $sub->whereNotNull('q.scenario_group_id');
                    if ($hasPresTypes) {
                        $sub->orWhere('ptypes.allows_multiple_mcqs', 1);
                    }
                });
            } else {
                $presId = (int) $filters['question_presentation_type_id'];
                if ($hasPresTypes && DB::table('question_presentation_type_tbl')->where('id', $presId)->where('allows_multiple_mcqs', 0)->exists()) {
                    $query->where(function ($sub) use ($presId) {
                        $sub->where('q.question_presentation_type_id', $presId)
                            ->orWhereNull('q.question_presentation_type_id');
                    });
                } else {
                    $query->where('q.question_presentation_type_id', $presId);
                }
            }
        }
        if (!empty($filters['difficulty'])) {
            $query->where('q.difficulty', (int) $filters['difficulty']);
        }
        if (!empty($filters['scenario_group_id'])) {
            $query->where('q.scenario_group_id', (int) $filters['scenario_group_id']);
        }
        if (!empty($filters['language'])) {
            if ($filters['language'] === 'en') {
                $query->whereNotNull('q.question')->where('q.question', '!=', '');
            } elseif ($filters['language'] === 'ur') {
                $query->whereNotNull('q.question_um')->where('q.question_um', '!=', '');
            } elseif ($filters['language'] === 'both') {
                $query->whereNotNull('q.question')->where('q.question', '!=', '')
                    ->whereNotNull('q.question_um')->where('q.question_um', '!=', '');
            }
        }
        if (!empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($sub) use ($search) {
                $sub->where('q.question', 'like', "%{$search}%")
                    ->orWhere('q.question_um', 'like', "%{$search}%")
                    ->orWhere('topics.topic_name', 'like', "%{$search}%");
                if (is_numeric($search)) {
                    $sub->orWhere('q.id', (int) $search);
                }
            });
        }

        $perPage = min(max((int) ($filters['per_page'] ?? 15), 1), 50);
        $paginator = $query->paginate($perPage);

        $questionIds = $paginator->getCollection()->pluck('id')->all();
        $optionsByQuestion = !empty($questionIds)
            ? DB::table('exam_question_options_tbl')
                ->whereIn('question_id', $questionIds)
                ->orderBy('id')
                ->get(['id', 'question_id', 'option', 'option_um', 'is_answer'])
                ->groupBy('question_id')
            : collect();

        $paginator->setCollection(
            $paginator->getCollection()->map(function ($row) use ($optionsByQuestion) {
                $options = ($optionsByQuestion->get($row->id) ?? collect())->values()->map(fn ($o) => [
                    'id' => (int) $o->id,
                    'text' => $o->option,
                    'text_um' => $o->option_um,
                    'is_correct' => (bool) $o->is_answer,
                ])->all();

                return $this->formatQuestionPayload($row, $options);
            })
        );

        return $paginator;
    }

    public function getQuestionDetail(int $id): array
    {
        $row = $this->fetchQuestionRowById($id);
        if (!$row) {
            abort(404, 'Question not found.');
        }

        $options = DB::table('exam_question_options_tbl')
            ->where('question_id', $id)
            ->orderBy('id')
            ->get(['id', 'option', 'option_um', 'is_answer'])
            ->map(fn ($o) => [
                'id' => (int) $o->id,
                'text' => $o->option,
                'text_um' => $o->option_um,
                'is_correct' => (bool) $o->is_answer,
            ])->values()->all();

        $formatted = $this->formatQuestionPayload($row, $options);

        $scenarioQuestions = [];
        if (!empty($row->scenario_group_id)) {
            $siblingRows = DB::table('exam_question_tbl')
                ->where('scenario_group_id', (int) $row->scenario_group_id)
                ->where('activate', 1)
                ->orderBy('scenario_question_order')
                ->orderBy('id')
                ->get(['id']);

            $siblingIds = $siblingRows->pluck('id')->all();
            $siblingOptions = !empty($siblingIds)
                ? DB::table('exam_question_options_tbl')
                    ->whereIn('question_id', $siblingIds)
                    ->orderBy('id')
                    ->get(['id', 'question_id', 'option', 'option_um', 'is_answer'])
                    ->groupBy('question_id')
                : collect();

            foreach ($siblingIds as $sibId) {
                $sibRow = $this->fetchQuestionRowById((int) $sibId);
                if (!$sibRow) {
                    continue;
                }
                $sibOpts = ($siblingOptions->get($sibId) ?? collect())->values()->map(fn ($o) => [
                    'id' => (int) $o->id,
                    'text' => $o->option,
                    'text_um' => $o->option_um,
                    'is_correct' => (bool) $o->is_answer,
                ])->all();
                $scenarioQuestions[] = $this->formatQuestionPayload($sibRow, $sibOpts);
            }
        }

        $formatted['scenario_questions'] = $scenarioQuestions;

        return $formatted;
    }

    private function fetchQuestionRowById(int $id): ?object
    {
        $hasBoards = Schema::hasTable('curriculum_board_tbl');
        $hasSlo = Schema::hasTable('slo_topic_tbl') && Schema::hasColumn('exam_question_tbl', 'slo_topic_id');
        $hasSloCog = $hasSlo && Schema::hasColumn('slo_topic_tbl', 'cognitive_level');
        $hasPresTypes = Schema::hasTable('question_presentation_type_tbl');
        $hasScenarioGroups = Schema::hasTable('question_scenario_groups_tbl');
        $hasCogDomain = Schema::hasTable('cognitive_domain_tbl') && Schema::hasColumn('exam_question_tbl', 'cognitive_domain');

        $query = DB::table('exam_question_tbl as q')
            ->leftJoin('book_unit_topic_tbl as topics', 'q.topic_id', '=', 'topics.id')
            ->leftJoin('book_unit_tbl as units', function ($join) {
                $join->on(DB::raw('COALESCE(q.unit_id, topics.unit_id)'), '=', 'units.id');
            })
            ->leftJoin('book_tbl as books', function ($join) {
                $join->on(DB::raw('COALESCE(q.book_id, units.book_id)'), '=', 'books.id');
            })
            ->leftJoin('class_tbl as classes', 'books.class_id', '=', 'classes.id')
            ->leftJoin('subject_tbl as subjects', 'books.subject_id', '=', 'subjects.id');

        if ($hasBoards) {
            $query->leftJoin('curriculum_board_tbl as boards', 'books.curriculum_board_id', '=', 'boards.id');
        }
        if ($hasCogDomain) {
            $query->leftJoin('cognitive_domain_tbl as cog', 'q.cognitive_domain', '=', 'cog.id');
        }
        if ($hasPresTypes) {
            $query->leftJoin('question_presentation_type_tbl as ptypes', 'q.question_presentation_type_id', '=', 'ptypes.id');
        }
        if ($hasScenarioGroups) {
            $query->leftJoin('question_scenario_groups_tbl as sgroups', 'q.scenario_group_id', '=', 'sgroups.id');
        }
        if ($hasSlo) {
            $query->leftJoin('slo_topic_tbl as slo', 'q.slo_topic_id', '=', 'slo.id');
        }

        return $query->select([
            'q.id',
            'q.question',
            'q.question_um',
            'q.explanation',
            'q.explanation_um',
            'q.is_mcq',
            'q.has_diagram',
            'q.difficulty',
            'q.marks',
            'q.status',
            'q.activate',
            'q.topic_id',
            'topics.topic_name',
            'topics.topic_name_um',
            DB::raw('COALESCE(q.unit_id, topics.unit_id) as unit_id'),
            'units.unit_name',
            DB::raw('COALESCE(q.book_id, units.book_id) as book_id'),
            'books.book_name',
            'books.class_id',
            'classes.class_name',
            'classes.class_name_um',
            'books.subject_id',
            'subjects.subject_name',
            'subjects.subject_name_um',
            'books.curriculum_board_id',
            $hasBoards ? 'boards.name as board_name' : DB::raw('NULL as board_name'),
            'q.question_presentation_type_id',
            $hasPresTypes ? 'ptypes.type_name as presentation_type_name' : DB::raw('NULL as presentation_type_name'),
            $hasPresTypes ? 'ptypes.code as presentation_type_code' : DB::raw('NULL as presentation_type_code'),
            $hasPresTypes ? 'ptypes.allows_multiple_mcqs as allows_multiple_mcqs' : DB::raw('0 as allows_multiple_mcqs'),
            'q.scenario_group_id',
            'q.scenario_question_order',
            $hasScenarioGroups ? 'sgroups.title as scenario_title' : DB::raw('NULL as scenario_title'),
            $hasScenarioGroups ? 'sgroups.scenario_text' : DB::raw('NULL as scenario_text'),
            $hasScenarioGroups ? 'sgroups.scenario_text_um' : DB::raw('NULL as scenario_text_um'),
            $hasScenarioGroups ? 'sgroups.scenario_image' : DB::raw('NULL as scenario_image'),
            $hasSlo ? 'q.slo_topic_id' : DB::raw('NULL as slo_topic_id'),
            $hasSlo ? 'slo.slo_code' : DB::raw('NULL as slo_code'),
            $hasSlo ? 'slo.slo_title' : DB::raw('NULL as slo_title'),
            $hasSloCog ? 'slo.cognitive_level as slo_cognitive_level' : DB::raw('NULL as slo_cognitive_level'),
            $hasCogDomain ? 'cog.name as cognitive_domain_name' : DB::raw('NULL as cognitive_domain_name'),
            $hasCogDomain ? 'cog.short as cognitive_domain_short' : DB::raw('NULL as cognitive_domain_short'),
        ])->where('q.id', $id)->first();
    }

    private function formatQuestionPayload(object $row, array $options): array
    {
        // Legacy NULL question_presentation_type_id must be interpreted as Straight MCQ
        $isScenario = !empty($row->scenario_group_id) || ((bool) ($row->allows_multiple_mcqs ?? false));
        $presentationCode = $row->presentation_type_code ?: ($isScenario ? 'scenario' : 'straight');
        $presentationName = $row->presentation_type_name ?: ($isScenario ? 'Scenario MCQ' : 'Straight MCQ');

        $correctIndex = null;
        $correctOption = null;
        foreach ($options as $idx => $opt) {
            if (!empty($opt['is_correct'])) {
                $correctIndex = $idx;
                $correctOption = $opt;
                break;
            }
        }

        return [
            'id' => (int) $row->id,
            'question' => $row->question,
            'question_um' => $row->question_um,
            'explanation' => $row->explanation,
            'explanation_um' => $row->explanation_um,
            'options' => $options,
            'correct_option_index' => $correctIndex,
            'correct_option' => $correctOption,
            'is_mcq' => (bool) $row->is_mcq,
            'has_diagram' => (bool) $row->has_diagram,
            'difficulty' => $row->difficulty !== null ? (int) $row->difficulty : null,
            'marks' => $row->marks !== null ? (float) $row->marks : null,
            'presentation_type' => [
                'id' => $row->question_presentation_type_id ? (int) $row->question_presentation_type_id : null,
                'name' => $presentationName,
                'code' => $presentationCode,
                'is_scenario' => $isScenario,
            ],
            'scenario_group_id' => $row->scenario_group_id ? (int) $row->scenario_group_id : null,
            'scenario_question_order' => $row->scenario_question_order !== null ? (int) $row->scenario_question_order : null,
            'scenario' => $row->scenario_group_id ? [
                'id' => (int) $row->scenario_group_id,
                'title' => $row->scenario_title,
                'text' => $row->scenario_text,
                'text_um' => $row->scenario_text_um,
                'image' => $row->scenario_image,
            ] : null,
            'academic' => [
                'board_id' => $row->curriculum_board_id ? (int) $row->curriculum_board_id : null,
                'board_name' => $row->board_name,
                'class_id' => $row->class_id ? (int) $row->class_id : null,
                'class_name' => $row->class_name,
                'class_name_um' => $row->class_name_um,
                'subject_id' => $row->subject_id ? (int) $row->subject_id : null,
                'subject_name' => $row->subject_name,
                'subject_name_um' => $row->subject_name_um,
                'book_id' => $row->book_id ? (int) $row->book_id : null,
                'book_name' => $row->book_name,
                'unit_id' => $row->unit_id ? (int) $row->unit_id : null,
                'unit_name' => $row->unit_name,
                'topic_id' => $row->topic_id ? (int) $row->topic_id : null,
                'topic_name' => $row->topic_name,
                'topic_name_um' => $row->topic_name_um,
                'slo_topic_id' => $row->slo_topic_id ? (int) $row->slo_topic_id : null,
                'slo_code' => $row->slo_code,
                'slo_title' => $row->slo_title,
                'cognitive_domain' => $row->cognitive_domain_name ?? ($row->slo_cognitive_level ? match ($row->slo_cognitive_level) {
                    'K' => 'Knowledge',
                    'U' => 'Understanding',
                    'A' => 'Application',
                    'P' => 'Problem Solving',
                    default => $row->slo_cognitive_level,
                } : null),
                'cognitive_domain_short' => $row->cognitive_domain_short ?? ($row->slo_cognitive_level ?? null),
                'difficulty' => $row->difficulty !== null ? (int) $row->difficulty : null,
                'marks' => $row->marks !== null ? (float) $row->marks : null,
                'presentation_type' => $presentationName,
            ],
        ];
    }

    public function listAccounts(): Collection
    {
        return SocialMediaAccount::query()
            ->with('connectedBy:id,name,email')
            ->orderBy('id')
            ->get();
    }

    public function draftValidationRules(bool $isUpdate = false): array
    {
        $requiredOrSometimes = $isUpdate ? 'sometimes' : 'required';

        return [
            'title' => [$requiredOrSometimes, 'string', 'max:200'],
            'format' => [$requiredOrSometimes, Rule::in(SocialPost::FORMATS)],
            'template_id' => [$requiredOrSometimes, 'integer', 'exists:social_post_templates,id'],
            'language_mode' => ['sometimes', Rule::in(SocialPost::LANGUAGE_MODES)],
            'caption_fb' => ['nullable', 'string', 'max:5000'],
            'caption_ig' => ['nullable', 'string', 'max:2200'],
            'hashtags' => ['nullable', 'string', 'max:1000'],
            'scheduled_at' => ['nullable', 'date'],
            'scheduled_timezone' => ['nullable', 'timezone'],
            'items' => ['sometimes', 'array', 'max:10'],
            'items.*.slide_order' => ['required_with:items', 'integer', 'min:1', 'max:10'],
            'items.*.slide_type' => ['required_with:items', Rule::in(SocialPostItem::SLIDE_TYPES)],
            'items.*.exam_question_id' => ['nullable', 'integer', 'exists:exam_question_tbl,id'],
            'items.*.scenario_group_id' => ['nullable', 'integer', 'exists:question_scenario_groups_tbl,id'],
            'items.*.content_snapshot' => ['required_with:items', 'array'],
            'items.*.rendered_s3_key' => ['nullable', 'string', 'max:500'],
            'items.*.rendered_cdn_url' => ['nullable', 'url', 'max:500'],
            'items.*.width' => ['nullable', 'integer', 'min:100', 'max:4096'],
            'items.*.height' => ['nullable', 'integer', 'min:100', 'max:4096'],
            'target_account_ids' => ['sometimes', 'array', 'max:10'],
            'target_account_ids.*' => ['integer', 'exists:social_media_accounts,id'],
        ];
    }

    public function createDraft(User $actor, array $data): SocialPost
    {
        $template = SocialPostTemplate::whereKey($data['template_id'])->firstOrFail();
        if (!$template->is_active) {
            throw ValidationException::withMessages(['template_id' => 'The selected template is inactive.']);
        }

        if ($template->format !== $data['format']) {
            throw ValidationException::withMessages(['format' => 'Post format must match the selected template format.']);
        }

        $timezone = $data['scheduled_timezone'] ?? 'Asia/Karachi';
        $scheduledUtc = !empty($data['scheduled_at'])
            ? $this->toAppTimezone(Carbon::parse($data['scheduled_at'], $timezone))
            : null;

        return DB::transaction(function () use ($actor, $data, $timezone, $scheduledUtc) {
            $post = SocialPost::create([
                'title' => trim($data['title']),
                'format' => $data['format'],
                'template_id' => (int) $data['template_id'],
                'language_mode' => $data['language_mode'] ?? SocialPost::LANG_EN,
                'caption_fb' => $data['caption_fb'] ?? null,
                'caption_ig' => $data['caption_ig'] ?? null,
                'hashtags' => $data['hashtags'] ?? null,
                'status' => SocialPost::STATUS_DRAFT,
                'scheduled_at_utc' => $scheduledUtc,
                'scheduled_timezone' => $timezone,
                'created_by' => $actor->id,
            ]);

            if (!empty($data['items'])) {
                $this->syncItems($post, $data['items']);
            }

            if (!empty($data['target_account_ids'])) {
                $this->syncPublications($post, $data['target_account_ids']);
            }

            $this->recordStatusLog($post, $actor, null, SocialPost::STATUS_DRAFT, 'created');

            return $this->getPost($post->id);
        });
    }

    public function updateDraft(User $actor, int $postId, array $data): SocialPost
    {
        $post = SocialPost::with('items')->findOrFail($postId);

        if (!in_array($post->status, SocialPost::EDITABLE_STATUSES, true)) {
            throw ValidationException::withMessages([
                'status' => 'Only draft, pending-approval, approved (reverts to draft), or rejected posts can be edited.',
            ]);
        }

        $nextTemplateId = (int) ($data['template_id'] ?? $post->template_id);
        $nextFormat = $data['format'] ?? $post->format;
        $template = SocialPostTemplate::whereKey($nextTemplateId)->firstOrFail();

        if (!$template->is_active && array_key_exists('template_id', $data)) {
            throw ValidationException::withMessages(['template_id' => 'The selected template is inactive.']);
        }

        if ($template->format !== $nextFormat) {
            throw ValidationException::withMessages(['format' => 'Post format must match the selected template format.']);
        }

        $timezone = $data['scheduled_timezone'] ?? $post->scheduled_timezone ?? 'Asia/Karachi';
        $scheduledUtc = array_key_exists('scheduled_at', $data)
            ? (!empty($data['scheduled_at']) ? $this->toAppTimezone(Carbon::parse($data['scheduled_at'], $timezone)) : null)
            : $post->scheduled_at_utc;

        return DB::transaction(function () use ($actor, $post, $data, $nextTemplateId, $nextFormat, $timezone, $scheduledUtc) {
            $previousStatus = $post->status;
            $wasApproved = $previousStatus === SocialPost::STATUS_APPROVED;

            $updates = [
                'title' => array_key_exists('title', $data) ? trim($data['title']) : $post->title,
                'format' => $nextFormat,
                'template_id' => $nextTemplateId,
                'language_mode' => $data['language_mode'] ?? $post->language_mode,
                'caption_fb' => array_key_exists('caption_fb', $data) ? $data['caption_fb'] : $post->caption_fb,
                'caption_ig' => array_key_exists('caption_ig', $data) ? $data['caption_ig'] : $post->caption_ig,
                'hashtags' => array_key_exists('hashtags', $data) ? $data['hashtags'] : $post->hashtags,
                'scheduled_at_utc' => $scheduledUtc,
                'scheduled_timezone' => $timezone,
            ];

            if ($wasApproved || $previousStatus === SocialPost::STATUS_REJECTED) {
                $updates['status'] = SocialPost::STATUS_DRAFT;
                $updates['approved_by'] = null;
                $updates['approved_at'] = null;
                $updates['approved_content_hash'] = null;
            }

            $post->update($updates);

            if (array_key_exists('items', $data)) {
                $post->items()->delete();
                if (!empty($data['items'])) {
                    $this->syncItems($post, $data['items']);
                }
            }

            if (array_key_exists('target_account_ids', $data)) {
                $this->syncPublications($post, $data['target_account_ids'] ?? []);
            }

            if ($wasApproved) {
                $this->recordStatusLog(
                    $post,
                    $actor,
                    $previousStatus,
                    SocialPost::STATUS_DRAFT,
                    'approval_invalidated_on_edit',
                    'Approved post content was modified; re-approval is required.'
                );
            } elseif ($previousStatus === SocialPost::STATUS_REJECTED) {
                $this->recordStatusLog($post, $actor, $previousStatus, SocialPost::STATUS_DRAFT, 'edited');
            }

            return $this->getPost($post->id);
        });
    }

    public function submitForApproval(User $actor, int $postId): SocialPost
    {
        $post = SocialPost::with('items')->findOrFail($postId);

        if (!in_array($post->status, [SocialPost::STATUS_DRAFT, SocialPost::STATUS_REJECTED], true)) {
            throw ValidationException::withMessages([
                'status' => 'Only draft or rejected posts can be submitted for approval.',
            ]);
        }

        $this->validatePostMediaAndAccounts($post, requireActiveAccount: false);

        return DB::transaction(function () use ($actor, $post) {
            $fromStatus = $post->status;
            $post->update([
                'status' => SocialPost::STATUS_PENDING_APPROVAL,
                'submitted_by' => $actor->id,
                'submitted_at' => now(),
                'rejected_by' => null,
                'rejected_at' => null,
                'rejection_reason' => null,
                'approved_by' => null,
                'approved_at' => null,
                'approved_content_hash' => null,
            ]);

            $this->recordStatusLog($post, $actor, $fromStatus, SocialPost::STATUS_PENDING_APPROVAL, 'submitted_for_approval');

            return $this->getPost($post->id);
        });
    }

    public function approvePost(User $actor, int $postId): SocialPost
    {
        $post = SocialPost::with('items')->findOrFail($postId);

        if ((int) $post->created_by === (int) $actor->id) {
            throw new AuthorizationException('Creators cannot approve their own social posts.');
        }

        if (!in_array($post->status, [SocialPost::STATUS_DRAFT, SocialPost::STATUS_PENDING_APPROVAL], true)) {
            throw ValidationException::withMessages([
                'status' => 'Only draft or pending-approval posts can be approved.',
            ]);
        }

        $this->validatePostMediaAndAccounts($post, requireActiveAccount: true);

        return DB::transaction(function () use ($actor, $post) {
            $fromStatus = $post->status;
            $contentHash = $this->computeContentHash($post);

            $post->update([
                'status' => SocialPost::STATUS_APPROVED,
                'approved_by' => $actor->id,
                'approved_at' => now(),
                'approved_content_hash' => $contentHash,
                'rejected_by' => null,
                'rejected_at' => null,
                'rejection_reason' => null,
            ]);

            $this->recordStatusLog($post, $actor, $fromStatus, SocialPost::STATUS_APPROVED, 'approved', null, [
                'content_hash' => $contentHash,
            ]);

            return $this->getPost($post->id);
        });
    }

    public function rejectPost(User $actor, int $postId, string $reason): SocialPost
    {
        $post = SocialPost::findOrFail($postId);

        if ((int) $post->created_by === (int) $actor->id) {
            throw new AuthorizationException('Creators cannot reject their own social posts.');
        }

        if (!in_array($post->status, [SocialPost::STATUS_DRAFT, SocialPost::STATUS_PENDING_APPROVAL], true)) {
            throw ValidationException::withMessages([
                'status' => 'Only draft or pending-approval posts can be rejected.',
            ]);
        }

        $trimmedReason = trim($reason);
        if ($trimmedReason === '') {
            throw ValidationException::withMessages([
                'rejection_reason' => 'A rejection reason is required.',
            ]);
        }

        return DB::transaction(function () use ($actor, $post, $trimmedReason) {
            $fromStatus = $post->status;
            $post->update([
                'status' => SocialPost::STATUS_REJECTED,
                'rejected_by' => $actor->id,
                'rejected_at' => now(),
                'rejection_reason' => $trimmedReason,
                'approved_by' => null,
                'approved_at' => null,
                'approved_content_hash' => null,
            ]);

            $this->recordStatusLog($post, $actor, $fromStatus, SocialPost::STATUS_REJECTED, 'rejected', $trimmedReason);

            return $this->getPost($post->id);
        });
    }

    public function schedulePost(User $actor, int $postId, array $data): SocialPost
    {
        return DB::transaction(function () use ($actor, $postId, $data) {
            $post = SocialPost::with('items')->lockForUpdate()->findOrFail($postId);

            if ($post->status === SocialPost::STATUS_SCHEDULED) {
                throw ValidationException::withMessages([
                    'status' => 'Post is already scheduled. Use reschedule to change its publish time.',
                ]);
            }

            if ($post->status !== SocialPost::STATUS_APPROVED) {
                throw ValidationException::withMessages([
                    'status' => 'Only approved posts can be scheduled.',
                ]);
            }

            $this->assertApprovalContentIntact($post);
            $this->validatePostMediaAndAccounts($post, requireActiveAccount: true);

            [$scheduledUtc, $timezone] = $this->parseAndValidateScheduleTime(
                $data['scheduled_at'],
                $data['scheduled_timezone'] ?? 'Asia/Karachi'
            );

            $accounts = $this->validateTargetAccounts($post, $data['target_account_ids'] ?? []);

            $post->update([
                'status' => SocialPost::STATUS_SCHEDULED,
                'scheduled_at_utc' => $scheduledUtc,
                'scheduled_timezone' => $timezone,
                'cancelled_at' => null,
                'cancelled_by' => null,
            ]);

            $this->syncScheduledPublications($post, $accounts, $scheduledUtc);

            $this->recordStatusLog($post, $actor, SocialPost::STATUS_APPROVED, SocialPost::STATUS_SCHEDULED, 'scheduled', null, [
                'scheduled_at_utc' => $scheduledUtc->toIso8601String(),
                'scheduled_timezone' => $timezone,
                'account_ids' => $accounts->pluck('id')->values()->all(),
            ]);

            return $this->getPost($post->id);
        });
    }

    public function reschedulePost(User $actor, int $postId, array $data): SocialPost
    {
        return DB::transaction(function () use ($actor, $postId, $data) {
            $post = SocialPost::with(['items', 'publications'])->lockForUpdate()->findOrFail($postId);

            if ($post->status !== SocialPost::STATUS_SCHEDULED) {
                throw ValidationException::withMessages([
                    'status' => 'Only scheduled posts can be rescheduled.',
                ]);
            }

            $this->assertApprovalContentIntact($post);

            [$scheduledUtc, $timezone] = $this->parseAndValidateScheduleTime(
                $data['scheduled_at'],
                $data['scheduled_timezone'] ?? $post->scheduled_timezone ?? 'Asia/Karachi'
            );

            $previousUtc = $post->scheduled_at_utc?->toIso8601String();

            if (!empty($data['target_account_ids'])) {
                $accounts = $this->validateTargetAccounts($post, $data['target_account_ids']);
                $this->syncScheduledPublications($post, $accounts, $scheduledUtc);
            } else {
                $post->publications()
                    ->where('status', SocialPostPublication::STATUS_PENDING)
                    ->update(['scheduled_at_utc' => $scheduledUtc]);
            }

            $post->update([
                'scheduled_at_utc' => $scheduledUtc,
                'scheduled_timezone' => $timezone,
            ]);

            $this->recordStatusLog($post, $actor, SocialPost::STATUS_SCHEDULED, SocialPost::STATUS_SCHEDULED, 'rescheduled', null, [
                'from_utc' => $previousUtc,
                'to_utc' => $scheduledUtc->toIso8601String(),
                'scheduled_timezone' => $timezone,
            ]);

            return $this->getPost($post->id);
        });
    }

    public function cancelPost(User $actor, int $postId, ?string $reason = null): SocialPost
    {
        return DB::transaction(function () use ($actor, $postId, $reason) {
            $post = SocialPost::with('publications')->lockForUpdate()->findOrFail($postId);

            if (in_array($post->status, [
                SocialPost::STATUS_PUBLISHING,
                SocialPost::STATUS_PUBLISHED,
                SocialPost::STATUS_PARTIALLY_PUBLISHED,
                SocialPost::STATUS_CANCELLED,
            ], true)) {
                throw ValidationException::withMessages([
                    'status' => 'Cannot cancel a post that is already publishing, published, or cancelled.',
                ]);
            }

            $fromStatus = $post->status;
            $now = now();

            $post->update([
                'status' => SocialPost::STATUS_CANCELLED,
                'cancelled_at' => $now,
                'cancelled_by' => $actor->id,
            ]);

            $post->publications()
                ->whereIn('status', [SocialPostPublication::STATUS_PENDING, SocialPostPublication::STATUS_QUEUED])
                ->update([
                    'status' => SocialPostPublication::STATUS_SKIPPED,
                    'cancelled_at' => $now,
                ]);

            $this->recordStatusLog(
                $post,
                $actor,
                $fromStatus,
                SocialPost::STATUS_CANCELLED,
                'cancelled',
                $reason ? trim($reason) : null
            );

            return $this->getPost($post->id);
        });
    }

    public function computeContentHash(SocialPost $post): string
    {
        $items = $post->relationLoaded('items')
            ? $post->items
            : $post->items()->get();

        $payload = [
            'title' => (string) $post->title,
            'format' => (string) $post->format,
            'template_id' => (int) $post->template_id,
            'language_mode' => (string) $post->language_mode,
            'caption_fb' => $post->caption_fb,
            'caption_ig' => $post->caption_ig,
            'hashtags' => $post->hashtags,
            'items' => $items->sortBy('slide_order')->values()->map(fn (SocialPostItem $item) => [
                'slide_order' => (int) $item->slide_order,
                'slide_type' => (string) $item->slide_type,
                'rendered_s3_key' => $item->rendered_s3_key,
                'rendered_cdn_url' => $item->rendered_cdn_url,
                'content_snapshot' => $item->content_snapshot,
            ])->all(),
        ];

        return hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function assertApprovalContentIntact(SocialPost $post): void
    {
        if (empty($post->approved_content_hash)) {
            return;
        }
        $currentHash = $this->computeContentHash($post);
        if (!hash_equals($post->approved_content_hash, $currentHash)) {
            throw ValidationException::withMessages([
                'content' => 'Post content changed after approval. Re-approval is required before scheduling.',
            ]);
        }
    }

    private function validatePostMediaAndAccounts(SocialPost $post, bool $requireActiveAccount): void
    {
        $items = $post->relationLoaded('items')
            ? $post->items->sortBy('slide_order')->values()
            : $post->items()->orderBy('slide_order')->get();

        if ($items->isEmpty()) {
            throw ValidationException::withMessages([
                'items' => 'At least one rendered slide is required before approval or scheduling.',
            ]);
        }

        if ($post->format === SocialPost::FORMAT_SINGLE && $items->count() !== 1) {
            throw ValidationException::withMessages([
                'items' => 'Single-image posts must contain exactly 1 slide.',
            ]);
        }

        if ($post->format === SocialPost::FORMAT_CAROUSEL && ($items->count() < 1 || $items->count() > 10)) {
            throw ValidationException::withMessages([
                'items' => 'Carousel posts must contain between 1 and 10 slides.',
            ]);
        }

        foreach ($items as $idx => $item) {
            if ((int) $item->slide_order !== ($idx + 1)) {
                throw ValidationException::withMessages([
                    'items' => 'Slide ordering must be contiguous starting at 1.',
                ]);
            }

            $cdnUrl = (string) ($item->rendered_cdn_url ?? '');
            if ($cdnUrl === '' || !filter_var($cdnUrl, FILTER_VALIDATE_URL) || !str_starts_with(strtolower($cdnUrl), 'https://')) {
                throw ValidationException::withMessages([
                    'items' => "Slide {$item->slide_order} is missing a valid public HTTPS CDN URL.",
                ]);
            }

            if (empty($item->rendered_s3_key)) {
                throw ValidationException::withMessages([
                    'items' => "Slide {$item->slide_order} is missing its S3 object key.",
                ]);
            }
        }

        if ($requireActiveAccount) {
            $hasActiveAccount = SocialMediaAccount::query()
                ->where('status', SocialMediaAccount::STATUS_ACTIVE)
                ->whereNotNull('access_token_encrypted')
                ->where(function ($q) {
                    $q->whereNull('token_expires_at')->orWhere('token_expires_at', '>', now());
                })
                ->exists();

            if (!$hasActiveAccount) {
                throw ValidationException::withMessages([
                    'accounts' => 'At least one connected, active Meta account is required before approval or scheduling.',
                ]);
            }
        }
    }

    private function validateTargetAccounts(SocialPost $post, array $accountIds): Collection
    {
        $uniqueIds = array_values(array_unique(array_map('intval', $accountIds)));
        if (empty($uniqueIds)) {
            throw ValidationException::withMessages([
                'target_account_ids' => 'Select at least one connected Facebook Page or Instagram Professional account.',
            ]);
        }

        $accounts = SocialMediaAccount::whereIn('id', $uniqueIds)->get();
        if ($accounts->count() !== count($uniqueIds)) {
            throw ValidationException::withMessages([
                'target_account_ids' => 'One or more selected social media accounts were not found.',
            ]);
        }

        foreach ($accounts as $account) {
            if ($account->status !== SocialMediaAccount::STATUS_ACTIVE || !$account->has_token) {
                throw ValidationException::withMessages([
                    'target_account_ids' => "Account '{$account->account_name}' is {$account->status} or disconnected.",
                ]);
            }
            if ($account->token_expires_at && $account->token_expires_at->isPast()) {
                throw ValidationException::withMessages([
                    'target_account_ids' => "Account '{$account->account_name}' token has expired.",
                ]);
            }
            if (!in_array($account->platform, SocialMediaAccount::PLATFORMS, true)) {
                throw ValidationException::withMessages([
                    'target_account_ids' => "Unsupported platform '{$account->platform}'.",
                ]);
            }
            if (!in_array($post->format, [SocialPost::FORMAT_SINGLE, SocialPost::FORMAT_CAROUSEL], true)) {
                throw ValidationException::withMessages([
                    'format' => "Platform '{$account->platform}' does not support format '{$post->format}'.",
                ]);
            }
        }

        return $accounts;
    }

    private function parseAndValidateScheduleTime(string $scheduledAt, string $timezone): array
    {
        if (!in_array($timezone, timezone_identifiers_list(), true)) {
            throw ValidationException::withMessages([
                'scheduled_timezone' => 'Invalid scheduling timezone.',
            ]);
        }

        try {
            $localTime = Carbon::parse($scheduledAt, $timezone);
        } catch (\Throwable) {
            throw ValidationException::withMessages([
                'scheduled_at' => 'Invalid scheduled date/time format.',
            ]);
        }

        $utcTime = $localTime->copy()->utc();
        if ($utcTime->lessThanOrEqualTo(now())) {
            throw ValidationException::withMessages([
                'scheduled_at' => 'Scheduled time must be in the future.',
            ]);
        }

        return [$this->toAppTimezone($utcTime), $timezone];
    }

    private function toAppTimezone(Carbon $moment): Carbon
    {
        return $moment->copy()->setTimezone((string) config('app.timezone', 'UTC'));
    }

    private function syncScheduledPublications(SocialPost $post, Collection $accounts, Carbon $scheduledUtc): void
    {
        $accountIds = $accounts->pluck('id')->all();

        $post->publications()
            ->where('status', SocialPostPublication::STATUS_PENDING)
            ->whereNotIn('social_media_account_id', $accountIds)
            ->delete();

        foreach ($accounts as $account) {
            $platform = $account->platform === SocialMediaAccount::PLATFORM_INSTAGRAM_BUSINESS
                ? SocialPostPublication::PLATFORM_INSTAGRAM
                : SocialPostPublication::PLATFORM_FACEBOOK;

            SocialPostPublication::updateOrCreate(
                [
                    'social_post_id' => $post->id,
                    'social_media_account_id' => $account->id,
                ],
                [
                    'platform' => $platform,
                    'idempotency_key' => SocialPostPublication::buildIdempotencyKey($post->id, $account->id),
                    'status' => SocialPostPublication::STATUS_PENDING,
                    'scheduled_at_utc' => $scheduledUtc,
                    'cancelled_at' => null,
                ]
            );
        }
    }

    private function recordStatusLog(
        SocialPost $post,
        User $actor,
        ?string $fromStatus,
        string $toStatus,
        string $action,
        ?string $reason = null,
        ?array $metadata = null
    ): void {
        SocialPostStatusLog::create([
            'social_post_id' => $post->id,
            'actor_id' => $actor->id,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'action' => $action,
            'reason' => $reason,
            'metadata' => $metadata,
            'created_at' => now(),
        ]);
    }

    private function syncItems(SocialPost $post, array $items): void
    {
        $orders = array_column($items, 'slide_order');
        if (count($orders) !== count(array_unique($orders))) {
            throw ValidationException::withMessages(['items' => 'Duplicate slide_order values are not allowed.']);
        }

        foreach ($items as $item) {
            SocialPostItem::create([
                'social_post_id' => $post->id,
                'slide_order' => (int) $item['slide_order'],
                'slide_type' => $item['slide_type'],
                'exam_question_id' => $item['exam_question_id'] ?? null,
                'scenario_group_id' => $item['scenario_group_id'] ?? null,
                'content_snapshot' => $item['content_snapshot'],
                'rendered_s3_key' => $item['rendered_s3_key'] ?? null,
                'rendered_cdn_url' => $item['rendered_cdn_url'] ?? null,
                'width' => $item['width'] ?? null,
                'height' => $item['height'] ?? null,
            ]);
        }
    }

    private function syncPublications(SocialPost $post, array $accountIds): void
    {
        $uniqueIds = array_values(array_unique(array_map('intval', $accountIds)));

        $post->publications()
            ->where('status', SocialPostPublication::STATUS_PENDING)
            ->whereNotIn('social_media_account_id', $uniqueIds)
            ->delete();

        if (empty($uniqueIds)) {
            return;
        }

        $accounts = SocialMediaAccount::whereIn('id', $uniqueIds)->get();

        foreach ($accounts as $account) {
            $platform = $account->platform === SocialMediaAccount::PLATFORM_INSTAGRAM_BUSINESS
                ? SocialPostPublication::PLATFORM_INSTAGRAM
                : SocialPostPublication::PLATFORM_FACEBOOK;

            SocialPostPublication::firstOrCreate(
                [
                    'social_post_id' => $post->id,
                    'social_media_account_id' => $account->id,
                ],
                [
                    'platform' => $platform,
                    'idempotency_key' => SocialPostPublication::buildIdempotencyKey($post->id, $account->id),
                    'status' => SocialPostPublication::STATUS_PENDING,
                    'attempt_count' => 0,
                ]
            );
        }
    }

    public function retryPublication(User $actor, int $postId, int $publicationId): SocialPost
    {
        if (!config('services.meta.publishing_enabled', false)) {
            throw ValidationException::withMessages([
                'publishing' => 'Social media publishing is currently disabled by server configuration.',
            ]);
        }

        $post = SocialPost::findOrFail($postId);
        if (in_array($post->status, [SocialPost::STATUS_CANCELLED, SocialPost::STATUS_DRAFT, SocialPost::STATUS_REJECTED], true)) {
            throw ValidationException::withMessages([
                'status' => 'Cannot retry publication for a cancelled, draft, or rejected post.',
            ]);
        }

        return DB::transaction(function () use ($actor, $post, $publicationId) {
            /** @var SocialPostPublication $pub */
            $pub = SocialPostPublication::with('account')
                ->where('social_post_id', $post->id)
                ->lockForUpdate()
                ->findOrFail($publicationId);

            if ($pub->status !== SocialPostPublication::STATUS_FAILED) {
                throw ValidationException::withMessages([
                    'publication' => 'Only failed publications can be retried.',
                ]);
            }

            $meta = is_array($pub->execution_metadata) ? $pub->execution_metadata : [];
            if (($meta['reconciliation_status'] ?? null) === 'needs_reconciliation') {
                throw ValidationException::withMessages([
                    'publication' => 'Publication outcome is ambiguous. Reconcile with Meta before retrying.',
                ]);
            }

            $account = $pub->account;
            if (!$account || $account->status !== SocialMediaAccount::STATUS_ACTIVE || !$account->has_token) {
                throw ValidationException::withMessages([
                    'account' => 'Target social media account is inactive or disconnected.',
                ]);
            }

            $pub->update([
                'status' => SocialPostPublication::STATUS_QUEUED,
                'is_permanent_failure' => false,
                'error_code' => null,
                'error_message' => null,
            ]);

            $this->recordStatusLog($post, $actor, $post->status, $post->status, 'publication_retry_queued', null, [
                'publication_id' => $pub->id,
                'platform' => $pub->platform,
            ]);

            PublishSocialPostJob::dispatch($pub->id)->afterCommit();

            return $this->getPost($post->id);
        });
    }

    public function reconcilePublication(User $actor, int $postId, int $publicationId): SocialPost
    {
        $post = SocialPost::findOrFail($postId);
        /** @var SocialPostPublication $pub */
        $pub = SocialPostPublication::with(['account', 'post'])
            ->where('social_post_id', $post->id)
            ->findOrFail($publicationId);

        if (!$pub->account) {
            throw ValidationException::withMessages(['account' => 'Target account not found.']);
        }

        $result = $pub->platform === SocialPostPublication::PLATFORM_INSTAGRAM
            ? app(InstagramBusinessPublisher::class)->reconcile($pub->account, $pub)
            : app(FacebookPagePublisher::class)->reconcile($pub->account, $pub);

        DB::transaction(function () use ($actor, $post, $pub, $result) {
            $locked = SocialPostPublication::lockForUpdate()->findOrFail($pub->id);
            $meta = is_array($locked->execution_metadata) ? $locked->execution_metadata : [];

            if (!empty($result['found'])) {
                $meta['reconciliation_status'] = 'reconciled_published';
                $locked->update([
                    'status' => SocialPostPublication::STATUS_PUBLISHED,
                    'external_post_id' => $result['external_post_id'],
                    'permalink' => $result['permalink'] ?? $locked->permalink,
                    'published_at' => $locked->published_at ?? now(),
                    'reconciled_at' => now(),
                    'is_permanent_failure' => false,
                    'error_code' => null,
                    'error_message' => null,
                    'execution_metadata' => $meta,
                ]);
                app(PublishSocialPostJob::class, ['publicationId' => $locked->id])->refreshParentPostStatus($post->id);
                $this->recordStatusLog($post, $actor, $post->status, $post->fresh()->status, 'publication_reconciled_published', null, [
                    'publication_id' => $locked->id,
                    'external_post_id' => $result['external_post_id'],
                ]);
            } else {
                $statusCode = $result['status_code'] ?? null;
                $meta['reconciliation_status'] = $statusCode === 'PUBLISHED_UNCONFIRMED'
                    ? 'needs_reconciliation'
                    : 'reconciled_not_found';

                $updates = [
                    'reconciled_at' => now(),
                    'execution_metadata' => $meta,
                ];

                if (!empty($result['clear_container'])) {
                    unset($meta['container_id']);
                    $updates['external_container_id'] = null;
                    $updates['execution_metadata'] = $meta;
                }

                $locked->update($updates);
                $this->recordStatusLog($post, $actor, $post->status, $post->status, 'publication_reconciled_not_found', null, [
                    'publication_id' => $locked->id,
                    'status_code' => $statusCode,
                ]);
            }
        });

        return $this->getPost($post->id);
    }
}
