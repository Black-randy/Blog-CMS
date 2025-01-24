<?php

namespace App\Http\Controllers;

use App\Models\Collection;
use App\Models\Project;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Illuminate\Validation\Rule;

class CollectionController extends Controller
{
    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request, Project $project)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:60',
            'slug' => [
                'required',
                'string',
                'max:60',
                Rule::notIn(['collections', 'files']),
                'unique:collections,slug,NULL,id,project_id,' . $project->id,
            ],
            'template_id' => 'nullable|integer|exists:collection_templates,id',
            'is_singleton' => 'sometimes|boolean',
        ]);

        $collection = $project->collections()->create([
            'name' => $validated['name'],
            'slug' => $validated['slug'],
            'is_singleton' => $validated['is_singleton'] ?? false,
        ]);

        $collection->order = $collection->id;
        $collection->save();

        if (!empty($validated['template_id'])) {
            $template = \App\Models\CollectionTemplate::with('fields')->find($validated['template_id']);

            if ($template) {
                foreach ($template->fields as $field) {
                    $collection->fields()->create([
                        'type' => $field->type,
                        'label' => $field->label,
                        'name' => $field->name,
                        'description' => $field->description,
                        'placeholder' => $field->placeholder,
                        'options' => $field->options,
                        'validations' => $field->validations,
                        'project_id' => $project->id,
                        'order' => $field->order,
                    ]);
                }
            }
        }

        return redirect()->route('projects.collections.show', [$project, $collection])
            ->with('success', 'Collection created successfully.');
    }

    /**
     * Display the specified resource.
     */
    public function show(Project $project, Collection $collection)
    {
        // For singleton collections, if an entry already exists, redirect straight to its edit page
        if ($collection->is_singleton) {
            $existingEntry = $collection->contentEntries()->latest('updated_at')->first();
            if ($existingEntry) {
                return redirect()->route('projects.collections.content.edit', [
                    'project' => $project->id,
                    'collection' => $collection->id,
                    'contentEntry' => $existingEntry->id,
                ]);
            } else {
                return redirect()->route('projects.collections.content.create', [
                    'project' => $project->id,
                    'collection' => $collection->id,
                ]);
            }
        }

        return Inertia::render('Collections/Show', [
            'project' => $project->load('collections'),
            'collection' => $collection->load('fields')
        ]);
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Project $project, Collection $collection)
    {
        return Inertia::render('Collections/Edit', [
            'project' => $project->load('collections'),
            'collection' => $collection->load('fields')
        ]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, Project $project, Collection $collection)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:60',
            'slug' => [
                'required',
                'string',
                'max:60',
                Rule::notIn(['collections', 'files']),
                'unique:collections,slug,' . $collection->id . ',id,project_id,' . $project->id,
            ],
        ]);

        $collection->update([
            'name' => $validated['name'],
            'slug' => $validated['slug'],
        ]);

        return back()->with('success', 'Collection updated successfully.');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Request $request, Project $project, Collection $collection)
    {
        $request->validate([
            'slug' => ['required', 'string', function ($attribute, $value, $fail) use ($collection) {
                if ($value !== $collection->slug) {
                    $fail('The collection slug does not match.');
                }
            }],
        ]);

        $collection->contentEntries()->forceDelete();
        $collection->fields()->forceDelete();
        $collection->forceDelete();

        return redirect()->route('projects.show', $project)
            ->with('success', 'Collection deleted successfully.');
    }

    /**
     * Reorder collections within a project.
     */
    public function reorder(Request $request, Project $project)
    {
        $validated = $request->validate([
            'collections' => 'required|array',
            'collections.*.id' => 'required|exists:collections,id',
            'collections.*.order' => 'required|integer|min:0',
        ]);

        foreach ($validated['collections'] as $item) {
            $collection = $project->collections()->find($item['id']);
            if ($collection) {
                $collection->update(['order' => $item['order']]);
            }
        }

        return response()->json(['message' => 'Collections reordered successfully']);
    }
}
