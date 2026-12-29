<?php

namespace App\Services\Exports;

use App\Data\Segments\SegmentConditionData;
use App\Data\Segments\SegmentRuleData;
use App\Enums\ExportFormat;
use App\Filament\Support\CustomFields\CustomFieldDefinitionFields;
use App\Models\CompanyCustomField;
use App\Models\CompanyType;
use App\Models\CustomField;
use App\Models\EmailTemplate;
use App\Models\LostReason;
use App\Models\PipelineStage;
use App\Models\Segment;
use App\Models\Tag;
use App\Services\ContactImportService;
use App\Services\Segments\SegmentConditionDescriber;
use App\Services\Segments\SegmentFieldCatalog;
use Closure;
use Illuminate\Support\Collection;

/**
 * Writes how one organization is set up (FEAT-222), as the `definitions/` files of the "Export everything" ZIP: the
 * tags, company types, contact custom fields, company custom fields, pipeline stages, lost reasons, segments and email
 * templates, in this order. The files are for reference only: they cannot be imported. Archived (soft-deleted) tags,
 * company types, custom fields and lost reasons are left out, because every query reads the model's default query.
 * Every header and cell goes through {@see ExportCells}, so a value starting with `=`, `+`, `-` or `@` is neutralised
 * in a CSV. A file is written even when it has no row (header row only).
 */
class OrganizationDefinitionsWriter
{
    public function __construct(private readonly int $organizationId) {}

    /**
     * What each file is written by, in the order of the ZIP: a closure taking the path of the file and returning the
     * number of rows written to it, keyed by the name of the entry without its extension.
     *
     * @return array<string, Closure(string): int>
     */
    public function parts(ExportFormat $format): array
    {
        return [
            'definitions/tags' => fn (string $path): int => $this->file(
                $path, $format, ['id', 'name', 'color'],
                Tag::query()->forOrganization($this->organizationId)->orderBy('id')->get(),
                fn (Tag $tag): array => [$tag->id, $tag->name, $tag->color ?? ''],
            ),
            'definitions/company-types' => fn (string $path): int => $this->file(
                $path, $format, ['id', 'name'],
                CompanyType::query()->forOrganization($this->organizationId)->orderBy('id')->get(),
                fn (CompanyType $type): array => [$type->id, $type->name],
            ),
            'definitions/contact-custom-fields' => fn (string $path): int => $this->file(
                $path, $format, $this->customFieldHeaders(),
                CustomField::query()->forOrganization($this->organizationId)->orderBy('order')->orderBy('id')->get(),
                fn (CustomField $field): array => $this->customFieldRow($field),
            ),
            'definitions/company-custom-fields' => fn (string $path): int => $this->file(
                $path, $format, $this->customFieldHeaders(),
                CompanyCustomField::query()->forOrganization($this->organizationId)->orderBy('order')->orderBy('id')->get(),
                fn (CompanyCustomField $field): array => $this->customFieldRow($field),
            ),
            'definitions/pipeline-stages' => fn (string $path): int => $this->file(
                $path, $format, ['id', 'pipeline', 'position', 'name', 'type', 'win probability', 'color', 'automatic task', 'task type', 'task due after (days)'],
                PipelineStage::query()->forOrganization($this->organizationId)->with('pipeline')->orderBy('pipeline_id')->orderBy('position')->get(),
                fn (PipelineStage $stage): array => [
                    $stage->id,
                    $stage->pipeline?->name ?? '',
                    $stage->position,
                    $stage->name,
                    $stage->type->getLabel() ?? '',
                    $stage->probability,
                    PipelineStage::COLORS[$stage->color] ?? (string) $stage->color,
                    ...$this->automaticTaskCells($stage),
                ],
            ),
            'definitions/lost-reasons' => fn (string $path): int => $this->file(
                $path, $format, ['id', 'name'],
                LostReason::query()->forOrganization($this->organizationId)->orderBy('id')->get(),
                fn (LostReason $reason): array => [$reason->id, $reason->name],
            ),
            'definitions/segments' => fn (string $path): int => $this->segmentsFile($path, $format),
            'definitions/email-templates' => fn (string $path): int => $this->file(
                $path, $format, ['id', 'name', 'subject', 'body'],
                EmailTemplate::query()->forOrganization($this->organizationId)->orderBy('id')->get(),
                fn (EmailTemplate $template): array => [$template->id, $template->name, $template->subject, $template->body],
            ),
        ];
    }

    /**
     * The task a deal gets when it enters the stage. Empty for a stage without one: its stored type and number of days
     * are only defaults.
     *
     * @return array{string, string, string|int}
     */
    private function automaticTaskCells(PipelineStage $stage): array
    {
        if ($stage->task_title === null) {
            return ['', '', ''];
        }

        return [$stage->task_title, $stage->task_type->getLabel() ?? '', $stage->task_due_in_days];
    }

    /**
     * @param  array<int, string>  $headers
     * @param  Collection<int, covariant object>  $records
     * @param  Closure(mixed): array<int, string|int|float>  $cells
     */
    private function file(string $path, ExportFormat $format, array $headers, Collection $records, Closure $cells): int
    {
        return ExportFileWriter::write(
            $path,
            ExportCells::headers($headers, $format),
            [$records],
            fn (mixed $record): array => ExportCells::row($cells($record), $format),
        );
    }

    /**
     * @return array<int, string>
     */
    private function customFieldHeaders(): array
    {
        return ['id', 'key', 'name', 'type', 'options', 'required', 'unique', 'order'];
    }

    /**
     * @return array<int, string|int>
     */
    private function customFieldRow(CustomField|CompanyCustomField $field): array
    {
        return [
            $field->id,
            $field->key,
            $field->name,
            CustomFieldDefinitionFields::TYPES[$field->type] ?? $field->type,
            collect($field->options ?? [])->pluck('label')->implode(ContactImportService::MULTI_VALUE_JOINER),
            $field->required ? 'Yes' : 'No',
            $field->unique ? 'Yes' : 'No',
            (int) $field->order,
        ];
    }

    private function segmentsFile(string $path, ExportFormat $format): int
    {
        $describer = new SegmentConditionDescriber(SegmentFieldCatalog::forOrganization($this->organizationId));

        return $this->file(
            $path, $format, ['id', 'name', 'status', 'published rules', 'rules being edited'],
            Segment::query()->forOrganization($this->organizationId)->orderBy('id')->get(),
            fn (Segment $segment): array => [
                $segment->id,
                $segment->name,
                $segment->status()->getLabel() ?? '',
                $segment->is_published ? $this->rulesText($segment->publishedRules(), $describer) : '',
                (! $segment->is_published || $segment->hasPendingChanges()) ? $this->rulesText($segment->workingRules(), $describer) : '',
            ],
        );
    }

    /**
     * The rules as sentences: "Rule 1: <condition> and <condition> OR Rule 2: (no conditions)". The describer escapes
     * every user value for HTML, so the tags are cut and the entities decoded again to get the literal text.
     *
     * @param  Collection<int, SegmentRuleData>  $rules
     */
    private function rulesText(Collection $rules, SegmentConditionDescriber $describer): string
    {
        return $rules->map(function (SegmentRuleData $rule) use ($describer): string {
            $conditions = collect($rule->conditions)
                ->map(fn (SegmentConditionData $condition): string => html_entity_decode(
                    strip_tags($describer->describe($condition)->toHtml()),
                    ENT_QUOTES | ENT_HTML5,
                    'UTF-8',
                ))
                ->implode(' and ');

            return "{$rule->name}: ".($conditions === '' ? '(no conditions)' : $conditions);
        })->implode(' OR ');
    }
}
