<?php

namespace App\Http\Controllers;

use Inertia\Inertia;
use App\Models\Project;
use App\Models\ContentEntry;
use App\Models\ContentFieldValue;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;

class ProjectController extends Controller
{
    public function store(Request $request): RedirectResponse 
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', 'not_regex:/[#$%^&*()+=\-\[\]\';,\/{}|":<>?~\\\\]/'],
            'default_locale' => 'required|string|max:255',
            'description' => 'nullable|string',
            'template_slug' => 'nullable|string',
            'with_demo_data' => 'sometimes|boolean',
        ]);

        $project = Project::create([
            'name' => $validated['name'],
            'description' => $validated['description'],
            'default_locale' => $validated['default_locale'],
            'locales' => [$validated['default_locale']],
            'disk' => 'public',
        ]);

        // Automatically add creator as member
        if (!auth()->user()->projects()->where('projects.id', $project->id)->exists() && !auth()->user()->can('access_all_projects')) {
            $project->members()->attach(auth()->id());
        }

        // Apply template collections/fields if provided
        if (!empty($validated['template_slug'])) {
            $this->applyTemplate($project, $validated['template_slug'], $validated['with_demo_data'] ?? false);
        }

        return redirect(route('projects.show', ['project' => $project], absolute: false));
    }

    protected function applyTemplate(Project $project, string $slug, bool $withDemoData = false): void
    {
        $templateRecord = \App\Models\ProjectTemplate::where('slug', $slug)->first();

        // Fallback to JSON file (legacy) if not found in DB
        if (!$templateRecord) {
            $path = resource_path('data/project_templates.json');
            if (!file_exists($path)) return;

            $templates = json_decode(file_get_contents($path), true) ?? [];
            $template = collect($templates)->firstWhere('slug', $slug);
        } else {
            $template = $templateRecord->data;
        }

        if (!$template || empty($template['collections'])) return;

        // Will collect relation field values to process after all entries are created
        $pendingRelations = [];

        DB::transaction(function () use ($template, $project, $withDemoData, &$pendingRelations) {
            $collectionsMap = [];

            // 1) Create collections and fields
            foreach ($template['collections'] as $colData) {
                $collection = $project->collections()->create([
                    'name' => $colData['name'],
                    'slug' => $colData['slug'],
                    'order' => $project->collections()->count() + 1,
                    'is_singleton' => $colData['is_singleton'] ?? false,
                ]);

                $collectionsMap[$collection->slug] = $collection;

                if (!empty($colData['fields']) && is_array($colData['fields'])) {
                    foreach ($colData['fields'] as $fieldIdx => $fieldData) {
                        $collection->fields()->create([
                            'type' => $fieldData['type'],
                            'label' => $fieldData['label'],
                            'name' => $fieldData['name'],
                            'description' => $fieldData['description'] ?? null,
                            'placeholder' => $fieldData['placeholder'] ?? null,
                            'options' => $fieldData['options'] ?? [],
                            'validations' => $fieldData['validations'] ?? [],
                            'project_id' => $project->id,
                            'order' => $fieldIdx + 1,
                        ]);
                    }
                }
            }

            // 2) Update relation fields so option "collection" stores internal collection ID (we imported by slug)
            foreach ($collectionsMap as $col) {
                $col->fields()->each(function ($field) use ($collectionsMap) {
                    if ($field->type !== 'relation' || !isset($field->options['relation']['collection'])) return;

                    $targetSlug = $field->options['relation']['collection'];
                    if (!isset($collectionsMap[$targetSlug])) return; // unknown target

                    $opts = $field->options;
                    $opts['relation']['type'] = $opts['relation']['type'] ?? 1;
                    $opts['relation']['collection'] = $collectionsMap[$targetSlug]->id;

                    $field->options = $opts;
                    $field->save();
                });
            }

            // 2) Seed demo data if requested
            $tempIdToEntryId = [];

            if ($withDemoData && !empty($template['demo_data']) && is_array($template['demo_data'])) {
                foreach ($template['demo_data'] as $demoGroup) {
                    $colSlug = $demoGroup['collection'] ?? null;
                    if (!$colSlug || !isset($collectionsMap[$colSlug])) continue;

                    $collection = $collectionsMap[$colSlug];
                    $fieldMap = $collection->fields()->get()->keyBy('name');

                    foreach ($demoGroup['entries'] as $entryData) {
                        $status = in_array(($entryData['status'] ?? 'draft'), ['draft', 'published']) ? $entryData['status'] : 'draft';

                        $entry = $collection->contentEntries()->create([
                            'project_id' => $project->id,
                            'locale'     => $entryData['locale'] ?? $project->default_locale,
                            'status'     => $status,
                            'created_by' => auth()->id(),
                            'updated_by' => auth()->id(),
                            'published_at' => $status === 'published' ? now() : null,
                        ]);

                        // Record mapping from temp id to real id
                        if (isset($entryData['id'])) {
                            $tempIdToEntryId[$entryData['id']] = $entry->id;
                        }

                        // Save field values
                        foreach ($entryData['fields'] as $fieldName => $value) {
                            if (!$fieldMap->has($fieldName)) continue;

                            $field = $fieldMap[$fieldName];
                            $column = $this->columnFor($field->type);

                            if ($field->type === 'relation') {
                                $identifiers = $value; // temp ids

                                $fv = $entry->fieldValues()->create([
                                    'project_id'    => $project->id,
                                    'collection_id' => $collection->id,
                                    'field_id'      => $field->id,
                                    'field_type'    => $field->type,
                                    'json_value'    => $identifiers,
                                ]);

                                $pendingRelations[] = [
                                    'fieldValue'  => $fv,
                                    'identifiers' => $identifiers,
                                ];
                            } else {
                                $entry->fieldValues()->create([
                                    'project_id'    => $project->id,
                                    'collection_id' => $collection->id,
                                    'field_id'      => $field->id,
                                    'field_type'    => $field->type,
                                    $column         => $value,
                                ]);
                            }
                        }
                    }
                }
            }

            /* ------------------------------------------------------------
             | Second pass – resolve relation identifiers to IDs          |
             ------------------------------------------------------------*/
            foreach ($pendingRelations as $rel) {
                $fieldValue   = $rel['fieldValue'];
                $identifiers  = is_array($rel['identifiers']) ? $rel['identifiers'] : [$rel['identifiers']];

                $resolvedIds = [];
                foreach ($identifiers as $identifier) {
                    if (empty($identifier)) continue;

                    if (isset($tempIdToEntryId[$identifier])) {
                        $resolvedIds[] = $tempIdToEntryId[$identifier];
                    }
                }

                // Ensure unique and re-index
                $resolvedIds = array_values(array_unique($resolvedIds));

                // Update json_value with numeric IDs
                $fieldValue->json_value = $resolvedIds;
                $fieldValue->save();

                // Create pivot rows
                foreach ($resolvedIds as $idx => $relId) {
                    $fieldValue->valueRelations()->create([
                        'related_id'   => $relId,
                        'related_type' => \App\Models\ContentEntry::class,
                        'sort_order'   => $idx,
                    ]);
                }
            }
        });
    }

    public function show(Project $project)
    {
        $project->load(['collections', 'members:id,name']);
        $project->loadCount(['assets', 'content', 'collections']);

        // Last API token usage (might be null)
        $lastUsed = $project->tokens()->max('last_used_at');
        $project->last_api_usage = $lastUsed;

        return Inertia::render('Projects/Show', [
            'project' => $project
        ]);
    }

    public function update(Request $request, Project $project)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', 'not_regex:/[#$%^&*()+=\-\[\]\';,\/{}|":<>?~\\\\]/'],
            'default_locale' => 'required|string|max:255',
            'description' => 'nullable|string',
        ]);

        $project->update($validated);

        // Update disk if provided separately (not part of validation)
        if ($request->filled('disk') && in_array($request->input('disk'), ['public','s3'])) {
            $project->disk = $request->input('disk');
            $project->save();
        }

        return redirect()->route('projects.settings.project', $project);
    }

    public function destroy(Project $project)
    {
        //delete asset metadata
        $project->assets()->each(function ($asset) {
            $asset->metadata()->delete();
        });
        //delete all assets
        $project->assets()->forceDelete();

        //delete collection fields
        $project->collections()->each(function ($collection) {
            $collection->fields()->forceDelete();
        });
        //delete collections
        $project->collections()->forceDelete();

        //delete content field values and relations
        $project->content()->each(function ($content) {
            $content->fieldValues()->each(function ($fieldValue) {
                $fieldValue->valueRelations()->forceDelete();
                $fieldValue->mediaRelations()->forceDelete();
            });
            $content->fieldValues()->forceDelete();
        });
        //delete content
        $project->content()->forceDelete();

        //delete asset folder
        \Illuminate\Support\Facades\Storage::disk($project->disk ?: config('filesystems.default', 'public'))->deleteDirectory('projects/' . $project->uuid);

        //delete project
        $project->forceDelete();

        return redirect()->route('dashboard')
            ->with('success', 'Project deleted successfully.');
    }

    /**
     * Clone a project (structure only, no content entries)
     */
    public function cloneProject(Request $request, Project $project)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', 'not_regex:/[#$%^&*()+=\-\[\]\\\';,\/{}|":<>?~]/'],
            'description' => 'nullable|string',
        ]);

        // Create new project copying settings from original
        $newProject = Project::create([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? $project->description,
            'default_locale' => $project->default_locale,
            'locales' => $project->locales,
            'disk' => $project->disk,
            'public_api' => false, // start disabled
        ]);

        // Attach current user as member if needed
        if (!auth()->user()->projects()->where('projects.id', $newProject->id)->exists() && !auth()->user()->can('access_all_projects')) {
            $newProject->members()->attach(auth()->id());
        }

        // Clone collections and fields
        foreach ($project->collections()->with('fields')->get() as $sourceCollection) {
            $cloneCollection = $newProject->collections()->create([
                'name' => $sourceCollection->name,
                'slug' => $sourceCollection->slug,
                'order' => $sourceCollection->order,
                'is_singleton' => $sourceCollection->is_singleton,
            ]);

            foreach ($sourceCollection->fields as $field) {
                $cloneCollection->fields()->create([
                    'type' => $field->type,
                    'label' => $field->label,
                    'name' => $field->name,
                    'description' => $field->description,
                    'placeholder' => $field->placeholder,
                    'options' => $field->options,
                    'validations' => $field->validations,
                    'project_id' => $newProject->id,
                    'order' => $field->order,
                ]);
            }
        }

        return response()->json([
            'redirect' => route('projects.show', $newProject),
        ], 201);
    }

    /**
     * Map a field type to the corresponding column in content_field_values table.
     */
    protected function columnFor(string $type): string
    {
        return match ($type) {
            'number' => 'number_value',
            'boolean' => 'boolean_value',
            'date' => 'date_value',
            'json', 'enumeration', 'relation', 'media' => 'json_value',
            default => 'text_value',
        };
    }
}
