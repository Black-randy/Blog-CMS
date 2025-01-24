<?php

namespace App\Http\Controllers\Api;

use App\Models\Collection;
use Illuminate\Http\Request;
use App\Http\Resources\ContentEntryResource;
use App\Http\Controllers\Controller;
use App\Models\ContentEntry;
use App\Models\ContentFieldValue;
use Illuminate\Support\Facades\Hash;
use App\Http\Requests\ContentRequest;

class ContentController extends Controller
{
    /**
     * List published content entries for a collection.
     * Route: GET /api/{collection}
     */
    public function index(Request $request, string $collection)
    {
        $project = $request->attributes->get('project');

        // Find collection within project
        $collection = Collection::where('project_id', $project->id)
            ->where('slug', $collection)
            ->first();

        if (!$collection) {
            return response()->json(['message' => 'Collection not found.'], 404);
        }

        // Base query
        $query = $collection->contentEntries();

        // Draft / published state handling
        $state = $request->query('state');
        if ($state === 'only_draft') {
            $query->where('status', 'draft');
        } elseif ($state === 'with_draft') {
            // no filter – include both
        } else {
            $query->where('status', 'published');
        }

        // Optional locale filter
        if ($locale = $request->query('locale')) {
            $query->where('locale', $locale);
        }

        // Optional field exclusion
        $excludeFields = $request->query('exclude');
        if ($excludeFields) {
            $excludeArray = is_array($excludeFields) ? $excludeFields : explode(',', $excludeFields);
            $excludeArray = array_map('trim', $excludeArray);
        }

        // Advanced where clauses
        if (is_array($request->query('where'))) {
            $coreColumns = ['id','uuid','locale','status','created_at','updated_at','published_at'];

            $applyCondition = function($boolean, $col, $operator, $val, $builder = null) use (&$query, $coreColumns) {
                $builder = $builder ?? $query;
                $opMap = [
                    'eq' => '=',
                    'lt' => '<',
                    'lte' => '<=',
                    'gt' => '>',
                    'gte' => '>=',
                    'not' => '!=',
                ];

                $operator = strtolower($operator);

                // Core columns
                if (in_array($col, $coreColumns)) {
                    if ($operator === 'in' || $operator === 'not_in') {
                        $method = $operator === 'in' ? ($boolean==='or'?'orWhereIn':'whereIn') : ($boolean==='or'?'orWhereNotIn':'whereNotIn');
                        $builder->{$method}($col, is_array($val)?$val:explode(',',$val));
                    } elseif ($operator === 'null' || $operator === 'not_null') {
                        $method = $operator === 'null' ? ($boolean==='or'?'orWhereNull':'whereNull') : ($boolean==='or'?'orWhereNotNull':'whereNotNull');
                        $builder->{$method}($col);
                    } elseif ($operator === 'between' || $operator === 'not_between') {
                        $vals = is_array($val)?$val:explode(',',$val);
                        $method = $operator === 'between' ? ($boolean==='or'?'orWhereBetween':'whereBetween') : ($boolean==='or'?'orWhereNotBetween':'whereNotBetween');
                        $builder->{$method}($col, $vals);
                    } elseif ($operator === 'like') {
                        $builder->{$boolean==='or'?'orWhere':'where'}($col, 'like', "%$val%");
                    } else { // eq, lt, etc.
                        $symbol = $opMap[$operator] ?? '=';
                        $builder->{$boolean==='or'?'orWhere':'where'}($col, $symbol, $val);
                    }
                } else {
                    // Custom field value with operator handling

                    // Special-case NOT operator first to avoid null-comparison pitfalls
                    if ($operator === 'not') {
                        $doesntHave = function($q) use ($col, $val) {
                            $q->whereHas('field', fn($f) => $f->where('name', $col))
                              ->where(function ($inner) use ($val) {
                                  $inner->where('text_value', $val)
                                        ->orWhereJsonContains('json_value', $val);
                              });
                        };

                        if ($boolean === 'or') {
                            // wrap in orWhere to mimic "orDoesntHave"
                            $builder->orWhere(function ($sub) use ($doesntHave) {
                                $sub->whereDoesntHave('fieldValues', $doesntHave);
                            });
                        } else {
                            $builder->whereDoesntHave('fieldValues', $doesntHave);
                        }

                        return; // done for NOT case
                    }

                    // All other operators handled via whereHas
                    $builder->{$boolean === 'or' ? 'orWhereHas' : 'whereHas'}('fieldValues', function ($q) use ($col, $operator, $val, $opMap) {
                        $q->whereHas('field', fn($f) => $f->where('name', $col));

                        $applyBasic = function ($q3, $comp, $v) {
                            $q3->where(function ($inner) use ($comp, $v) {
                                // Always compare against text & json values
                                $inner->where('text_value', $comp, $comp === 'like' ? "%$v%" : $v)
                                      ->orWhereJsonContains('json_value', $v);

                                // Only compare against number_value when the incoming value is truly numeric
                                if (is_numeric($v)) {
                                    $inner->orWhere('number_value', $comp, $v);
                                }

                                // Only compare against boolean_value when the incoming value can be evaluated as boolean
                                $booleanMap = ['true' => true, 'false' => false, '1' => true, '0' => false];
                                $vLower = is_string($v) ? strtolower($v) : $v;
                                if (isset($booleanMap[$vLower])) {
                                    $inner->orWhere('boolean_value', $comp, $booleanMap[$vLower]);
                                }
                            });
                        };

                        switch ($operator) {
                            case 'like':
                                $applyBasic($q, 'like', $val);
                                break;
                            case 'lt':
                            case 'lte':
                            case 'gt':
                            case 'gte':
                                $symbol = $opMap[$operator];
                                $applyBasic($q, $symbol, $val);
                                break;
                            case 'in':
                            case 'not_in':
                                $vals = is_array($val) ? $val : explode(',', $val);
                                $q->where(function ($inner) use ($vals, $operator) {
                                    foreach ($vals as $v) {
                                        $inner->{$operator === 'in' ? 'orWhere' : 'where'}('text_value', $operator === 'in' ? '=' : '!=', $v)
                                              ->orWhereJsonContains('json_value', $v);
                                    }
                                });
                                break;
                            case 'between':
                            case 'not_between':
                                $vals = is_array($val) ? $val : explode(',', $val);
                                if (count($vals) >= 2) {
                                    [$min, $max] = $vals;
                                    $method = $operator === 'between' ? 'whereBetween' : 'whereNotBetween';
                                    $q->where(function ($inner) use ($min, $max, $method) {
                                        // Only apply numeric between on number_value if both bounds are numeric
                                        if (is_numeric($min) && is_numeric($max)) {
                                            $inner->{$method}('number_value', [$min, $max]);
                                        }
                                        // Always allow text range check as fallback
                                        $inner->orWhere(function ($txt) use ($min, $max, $method) {
                                            $txt->{$method}('text_value', [$min, $max]);
                                        });
                                    });
                                }
                                break;
                            default: // eq etc.
                                $applyBasic($q, '=', $val);
                        }
                    });
                }
            };

            $whereParams = $request->query('where');

            // handle OR group
            $orGroup = $whereParams['or'] ?? [];
            unset($whereParams['or']);

            foreach ($whereParams as $field => $cond) {
                // Support for array-style grouping e.g. where[][tags]=News which gives numeric keys
                if (is_numeric($field)) {
                    foreach ($cond as $nestedField => $nestedCond) {
                        if (is_array($nestedCond)) {
                            $operatorKeys = ['eq','lt','lte','gt','gte','not','like','in','not_in','null','not_null','between','not_between'];
                            $firstKey = array_key_first($nestedCond);
                            if (in_array(strtolower($firstKey), $operatorKeys)) {
                                foreach ($nestedCond as $op=>$value) {
                                    $applyCondition('and',$nestedField,$op,$value);
                                }
                            } else {
                                // relation style nested under numeric key
                                foreach ($nestedCond as $subField=>$subVal) {
                                    if (is_array($subVal)) {
                                        foreach ($subVal as $op=>$val) {
                                            $query->whereHas('fieldValues', function($q) use ($nestedField,$subField,$op,$val,$applyCondition,$coreColumns) {
                                                $q->whereHas('field', fn($f)=>$f->where('name',$nestedField))
                                                  ->whereHas('valueRelations.related', function($relQ) use ($subField,$op,$val,$applyCondition,$coreColumns){
                                                        $applyCondition('and',$subField,$op,$val,$relQ);
                                                  });
                                            });
                                        }
                                    } else {
                                        $query->whereHas('fieldValues', function($q) use ($nestedField,$subField,$subVal,$applyCondition,$coreColumns){
                                            $q->whereHas('field', fn($f)=>$f->where('name',$nestedField))
                                              ->whereHas('valueRelations.related', function($relQ) use ($subField,$subVal,$applyCondition,$coreColumns){
                                                    $applyCondition('and',$subField,'eq',$subVal,$relQ);
                                              });
                                        });
                                    }
                                }
                            }
                        } else {
                            $applyCondition('and',$nestedField,'eq',$nestedCond);
                        }
                    }
                    continue; // move to next top-level where param
                }

                if (is_array($cond)) {
                    $operatorKeys = ['eq','lt','lte','gt','gte','not','like','in','not_in','null','not_null','between','not_between'];
                    $firstKey = array_key_first($cond);
                    if (in_array(strtolower($firstKey), $operatorKeys)) {
                        foreach ($cond as $op=>$value) {
                            $applyCondition('and',$field,$op,$value);
                        }
                    } else {
                        // treat as relation filter
                        foreach ($cond as $subField=>$subVal) {
                            if (is_array($subVal)) {
                                foreach ($subVal as $op=>$val) {
                                    $query->whereHas('fieldValues', function($q) use ($field,$subField,$op,$val,$applyCondition,$coreColumns) {
                                        $q->whereHas('field', fn($f)=>$f->where('name',$field))
                                          ->whereHas('valueRelations.related', function($relQ) use ($subField,$op,$val,$applyCondition,$coreColumns){
                                                $applyCondition('and',$subField,$op,$val,$relQ);
                                          });
                                    });
                                }
                            } else {
                                $query->whereHas('fieldValues', function($q) use ($field,$subField,$subVal,$applyCondition,$coreColumns){
                                    $q->whereHas('field', fn($f)=>$f->where('name',$field))
                                      ->whereHas('valueRelations.related', function($relQ) use ($subField,$subVal,$applyCondition,$coreColumns){
                                            $applyCondition('and',$subField,'eq',$subVal,$relQ);
                                      });
                                });
                            }
                        }
                    }
                } else {
                    $applyCondition('and',$field,'eq',$cond);
                }
            }

            foreach ($orGroup as $field => $cond) {
                if (is_numeric($field)) {
                    foreach ($cond as $nestedField => $nestedCond) {
                        if (is_array($nestedCond)) {
                            $operatorKeys = ['eq','lt','lte','gt','gte','not','like','in','not_in','null','not_null','between','not_between'];
                            $firstKey = array_key_first($nestedCond);
                            if (in_array(strtolower($firstKey), $operatorKeys)) {
                                foreach ($nestedCond as $op=>$value) {
                                    $applyCondition('or',$nestedField,$op,$value);
                                }
                            } else {
                                foreach ($nestedCond as $subField=>$subVal) {
                                    if (is_array($subVal)) {
                                        foreach ($subVal as $op=>$val) {
                                            $query->orWhere(function($outer) use ($nestedField,$subField,$op,$val,$applyCondition,$coreColumns){
                                                $outer->whereHas('fieldValues', function($q) use ($nestedField,$subField,$op,$val,$applyCondition,$coreColumns){
                                                    $q->whereHas('field', fn($f)=>$f->where('name',$nestedField))
                                                      ->whereHas('valueRelations.related', function($relQ) use ($subField,$op,$val,$applyCondition,$coreColumns){
                                                            $applyCondition('and',$subField,$op,$val,$relQ);
                                                      });
                                                });
                                            });
                                        }
                                    } else {
                                        $query->orWhere(function($outer) use ($nestedField,$subField,$subVal,$applyCondition,$coreColumns){
                                            $outer->whereHas('fieldValues', function($q) use ($nestedField,$subField,$subVal,$applyCondition,$coreColumns){
                                                $q->whereHas('field', fn($f)=>$f->where('name',$nestedField))
                                                  ->whereHas('valueRelations.related', function($relQ) use ($subField,$subVal,$applyCondition,$coreColumns){
                                                        $applyCondition('and',$subField,'eq',$subVal,$relQ);
                                                  });
                                            });
                                        });
                                    }
                                }
                            }
                        } else {
                            $applyCondition('or',$nestedField,'eq',$nestedCond);
                        }
                    }
                    continue;
                }
                if (is_array($cond)) {
                    $operatorKeys = ['eq','lt','lte','gt','gte','not','like','in','not_in','null','not_null','between','not_between'];
                    $firstKey = array_key_first($cond);
                    if (in_array(strtolower($firstKey), $operatorKeys)) {
                        foreach ($cond as $op=>$value) {
                            $applyCondition('or',$field,$op,$value);
                        }
                    } else {
                        // treat as relation filter
                        foreach ($cond as $subField=>$subVal) {
                            if (is_array($subVal)) {
                                foreach ($subVal as $op=>$val) {
                                    $query->orWhere(function($outer) use ($field,$subField,$op,$val,$applyCondition,$coreColumns) {
                                        $outer->whereHas('fieldValues', function($q) use ($field,$subField,$op,$val,$applyCondition,$coreColumns){
                                            $q->whereHas('field', fn($f)=>$f->where('name',$field))
                                              ->whereHas('valueRelations.related', function($relQ) use ($subField,$op,$val,$applyCondition,$coreColumns){
                                                    $applyCondition('and',$subField,$op,$val,$relQ);
                                              });
                                        });
                                    });
                                }
                            } else {
                                $query->orWhere(function($outer) use ($field,$subField,$subVal,$applyCondition,$coreColumns){
                                    $outer->whereHas('fieldValues', function($q) use ($field,$subField,$subVal,$applyCondition,$coreColumns){
                                        $q->whereHas('field', fn($f)=>$f->where('name',$field))
                                          ->whereHas('valueRelations.related', function($relQ) use ($subField,$subVal,$applyCondition,$coreColumns){
                                                $applyCondition('and',$subField,'eq',$subVal,$relQ);
                                          });
                                    });
                                });
                            }
                        }
                    }
                } else {
                    $applyCondition('or',$field,'eq',$cond);
                }
            }
        }

        // Singleton collection shortcut: return single entry object instead of list
        if ($collection->is_singleton) {
            $entry = $query->with([
                'fieldValues.field',
                'fieldValues.mediaRelations.asset.metadata',
                'fieldValues.valueRelations.related',
            ])->first();

            if (!$entry) {
                return response()->json(['message' => 'Content not found.'], 404);
            }

            return new ContentEntryResource($entry);
        }

        // Count shortcut
        if ($request->has('count')) {
            return response()->json(['count' => $query->count()]);
        }

        // Pagination-like limit & offset (ignored if paginate param provided)
        $paginate = (int) $request->query('paginate');
        if (!$paginate) {
            if ($limit = (int) $request->query('limit')) {
                $query->limit($limit);
            }
            if ($offset = (int) $request->query('offset')) {
                $query->offset($offset);
            }
        }

        // Sorting
        $sortParam = $request->query('sort');
        if ($sortParam) {
            $parts = explode(',', $sortParam);
            foreach ($parts as $part) {
                [$col, $dir] = array_pad(explode(':', $part), 2, 'ASC');
                $dir = strtoupper($dir) === 'DESC' ? 'DESC' : 'ASC';
                if (in_array($col, ['id','created_at','updated_at','published_at'])) {
                    $query->orderBy($col, $dir);
                }
            }
        } else {
            $query->orderBy('id', 'desc');
        }

        $with = [
            'fieldValues.field',
            'fieldValues.mediaRelations.asset.metadata',
            'fieldValues.valueRelations.related',
        ];

        // Apply field exclusion if specified
        if (!empty($excludeArray)) {
            $with['fieldValues'] = function ($query) use ($excludeArray) {
                $query->whereHas('field', function ($fieldQuery) use ($excludeArray) {
                    $fieldQuery->whereNotIn('name', $excludeArray);
                });
            };
        }

        if ($paginate) {
            $entries = $query->with($with)->paginate($paginate)->appends($request->query());
            return ContentEntryResource::collection($entries);
        }

        $entries = $query->with($with)->get();

        // If sort requested on a non-column, attempt field-based sort (only supports single field for now)
        if ($sortParam) {
            $firstPart = explode(',', $sortParam)[0];
            [$col, $dir] = array_pad(explode(':', $firstPart), 2, 'ASC');
            $dir = strtoupper($dir) === 'DESC' ? 'DESC' : 'ASC';

            if (!in_array($col, ['id','created_at','updated_at','published_at'])) {
                // Sort in memory using field value (text_value or number_value etc.)
                $entries = $entries->sortBy(function ($entry) use ($col) {
                    $val = $entry->fieldValues->firstWhere(fn($fv) => $fv->field && $fv->field->name === $col);
                    if (!$val) return null;
                    return $val->text_value ?? $val->number_value ?? $val->boolean_value ?? $val->date_value ?? $val->datetime_value ?? null;
                }, SORT_REGULAR, $dir === 'DESC');
            }
        }

        return ContentEntryResource::collection($entries);
    }

    /**
     * Display a single content entry by UUID
     * Route: GET /api/{collection}/{uuid}
     */
    public function show(Request $request, string $collection, string $uuid)
    {
        $project = $request->attributes->get('project');

        $collectionModel = Collection::where('project_id', $project->id)
            ->where('slug', $collection)
            ->first();

        if (!$collectionModel) {
            return response()->json(['message' => 'Collection not found.'], 404);
        }

        $entryQuery = $collectionModel->contentEntries()->where('uuid', $uuid);

        // Draft / published state handling (same semantics as list)
        $state = $request->query('state');
        if ($state === 'only_draft') {
            $entryQuery->where('status', 'draft');
        } elseif ($state === 'with_draft') {
            // include both
        } else {
            $entryQuery->where('status', 'published');
        }

        // Optional locale filter
        if ($locale = $request->query('locale')) {
            $entryQuery->where('locale', $locale);
        }

        $with = [
            'fieldValues.field',
            'fieldValues.mediaRelations.asset.metadata',
            'fieldValues.valueRelations.related',
        ];

        // Apply field exclusion if specified
        $excludeFields = $request->query('exclude');
        if ($excludeFields) {
            $excludeArray = is_array($excludeFields) ? $excludeFields : explode(',', $excludeFields);
            $excludeArray = array_map('trim', $excludeArray);
            
            $with['fieldValues'] = function ($query) use ($excludeArray) {
                $query->whereHas('field', function ($fieldQuery) use ($excludeArray) {
                    $fieldQuery->whereNotIn('name', $excludeArray);
                });
            };
        }

        $entry = $entryQuery->with($with)->first();

        if (!$entry) {
            return response()->json(['message' => 'Content not found.'], 404);
        }

        return new ContentEntryResource($entry);
    }

    /**
     * Create a new content entry within a collection
     * Route: POST /api/{collection}
     */
    public function store(ContentRequest $request, string $collection)
    {
        // Require sanctum token with create ability
        if (!auth('sanctum')->user() || !auth('sanctum')->user()->tokenCan('create')) {
            return response()->json(['message' => 'API token doesn\'t have the right abilities!'], 403);
        }

        $project = $request->attributes->get('project');

        // Locate collection by slug inside project
        $collectionModel = Collection::where('project_id', $project->id)
            ->where('slug', $collection)
            ->with('fields')
            ->first();

        if (!$collectionModel) {
            return response()->json(['message' => 'Collection not found.'], 404);
        }

        // Enforce single-entry rule for singleton collections
        if ($collectionModel->is_singleton) {
            $existingQuery = $collectionModel->contentEntries();
            // If request specifies locale, limit by that locale
            if ($request->filled('locale')) {
                $existingQuery->where('locale', $request->input('locale'));
            }

            if ($existingQuery->exists()) {
                return response()->json([
                    'message' => 'This collection is a singleton and already has an entry.'
                ], 422);
            }
        }

        // Validate and normalise basic params
        $status = $request->input('status', 'draft');
        if (!in_array($status, ['draft', 'published'])) {
            $status = 'draft';
        }

        $locale = $request->input('locale');

        // Create content entry
        $entry = new ContentEntry([
            'project_id'  => $project->id,
            'collection_id' => $collectionModel->id,
            'locale'      => $locale,
            'status'      => $status,
        ]);

        if ($status === 'published') {
            $entry->published_at = now();
        }

        $entry->save();

        // Persist field values
        $fieldData = $request->input('data', []);

        foreach ($fieldData as $fieldName => $value) {
            $field = $collectionModel->fields->firstWhere('name', $fieldName);
            if (!$field) {
                continue; // ignore unknown field
            }

            // Handle repeatable fields
            $isRepeatable = isset($field->options['repeatable']) && $field->options['repeatable'];

            if ($isRepeatable && is_array($value)) {
                foreach ($value as $item) {
                    $this->saveFieldValue($entry, $field, $item['value'] ?? null);
                }
            } else {
                $this->saveFieldValue($entry, $field, $value);
            }
        }

        // Reload with relations for the resource output
        $entry->load([
            'fieldValues.field',
            'fieldValues.mediaRelations.asset.metadata',
            'fieldValues.valueRelations.related',
        ]);

        return (new ContentEntryResource($entry))
                    ->response()
                    ->setStatusCode(201);
    }

    /**
     * Update an existing content entry
     * Route: PUT/PATCH /api/{collection}/{uuid}
     */
    public function update(ContentRequest $request, string $collection, string $uuid)
    {
        // Require sanctum token with update ability
        if (!auth('sanctum')->user() || !auth('sanctum')->user()->tokenCan('update')) {
            return response()->json(['message' => 'API token doesn\'t have the right abilities!'], 403);
        }

        $project = $request->attributes->get('project');

        // Resolve collection (slug only for API)
        $collectionModel = Collection::where('project_id', $project->id)
            ->where('slug', $collection)
            ->with('fields')
            ->first();

        if (!$collectionModel) {
            return response()->json(['message' => 'Collection not found.'], 404);
        }

        // Find entry by uuid inside collection
        $entry = $collectionModel->contentEntries()->where('uuid', $uuid)->first();

        if (!$entry) {
            return response()->json(['message' => 'Content not found.'], 404);
        }

        // Inject current entry into route parameters for unique validation exclusion
        $request->route()->setParameter('contentEntry', $entry);

        // Get status from request, default to existing
        $status = $request->input('status', $entry->status);
        if (!in_array($status, ['draft', 'published'])) {
            $status = $entry->status;
        }

        $entry->status = $status;
        $entry->locale = $request->input('locale', $entry->locale);
        $entry->updated_by = null;
        $entry->updated_at = now();

        if ($status === 'published' && !$entry->published_at) {
            $entry->published_at = now();
        }

        $entry->save();

        // Preserve existing password values when necessary
        $passwordFields = $collectionModel->fields()->where('type', 'password')->pluck('id');
        $existingPasswords = $entry->fieldValues()
            ->whereIn('field_id', $passwordFields)
            ->get()
            ->keyBy('field_id');

        $fieldData = $request->input('data', []);

        if ($request->isMethod('put')) {
            // Full replace: remove all existing values first
            $entry->fieldValues()->forceDelete();
        }

        foreach ($fieldData as $fieldName => $value) {
            $field = $collectionModel->fields->firstWhere('name', $fieldName);
            if (!$field) {
                continue;
            }

            // For PATCH/PUT: remove old values for just this field to replace
            $entry->fieldValues()->where('field_id', $field->id)->forceDelete();

            // Handle repeatable
            $isRepeatable = isset($field->options['repeatable']) && $field->options['repeatable'];

            if ($isRepeatable && is_array($value)) {
                foreach ($value as $item) {
                    $this->saveFieldValue($entry, $field, $item['value'] ?? null);
                }
            } else {
                // For password field on PATCH: keep existing if empty
                if ($field->type === 'password' && empty($value) && isset($existingPasswords[$field->id])) {
                    $this->saveFieldValue($entry, $field, $existingPasswords[$field->id]->text_value);
                } else {
                    $this->saveFieldValue($entry, $field, $value);
                }
            }
        }

        // Reload for resource output
        $entry->load([
            'fieldValues.field',
            'fieldValues.mediaRelations.asset.metadata',
            'fieldValues.valueRelations.related',
        ]);

        return new ContentEntryResource($entry);
    }

    /**
     * Delete a content entry (soft-delete by default, force delete with ?force=1)
     * Route: DELETE /api/{collection}/{uuid}
     */
    public function destroy(Request $request, string $collection, string $uuid)
    {
        // Require sanctum token with delete ability
        if (!auth('sanctum')->user() || !auth('sanctum')->user()->tokenCan('delete')) {
            return response()->json(['message' => 'API token doesn\'t have the right abilities!'], 403);
        }

        $project = $request->attributes->get('project');

        $collectionModel = Collection::where('project_id', $project->id)
            ->where('slug', $collection)
            ->first();

        if (!$collectionModel) {
            return response()->json(['message' => 'Collection not found.'], 404);
        }

        $entry = $collectionModel->contentEntries()->withTrashed()->where('uuid', $uuid)->first();

        if (!$entry) {
            return response()->json(['message' => 'Content not found.'], 404);
        }

        $entry->fieldValues()->forceDelete();
        $entry->forceDelete();

        return response()->json(['message' => 'Content deleted.'], 200);
    }

    /* ---------------------------------------------------------------------
     | Helper methods borrowed from the admin ContentController            |
     ---------------------------------------------------------------------*/

    protected function saveFieldValue($contentEntry, $field, $value)
    {
        // Skip empty non-required values
        if (is_null($value) || $value === '') {
            return;
        }

        $fieldValue = new ContentFieldValue([
            'project_id'       => $contentEntry->project_id,
            'collection_id'    => $contentEntry->collection_id,
            'content_entry_id' => $contentEntry->id,
            'field_id'         => $field->id,
            'field_type'       => $field->type,
        ]);

        switch ($field->type) {
            case 'number':
                $fieldValue->number_value = $value;
                break;
            case 'boolean':
                $fieldValue->boolean_value = (bool) $value;
                break;
            case 'date':
                // Support range & single date
                if (isset($field->options['mode']) && $field->options['mode'] === 'range') {
                    if (is_string($value)) {
                        [$start, $end] = array_pad(explode(' - ', $value), 2, null);
                        if (isset($field->options['includeTime']) && $field->options['includeTime']) {
                            $fieldValue->datetime_value = $start;
                            $fieldValue->datetime_value_end = $end;
                        } else {
                            $fieldValue->date_value = $start;
                            $fieldValue->date_value_end = $end;
                        }
                    }
                } else {
                    if (isset($field->options['includeTime']) && $field->options['includeTime']) {
                        $fieldValue->datetime_value = $value;
                    } else {
                        $fieldValue->date_value = $value;
                    }
                }
                break;
            case 'enumeration':
                // Ensure we always store an array of scalar values (no nested objects)
                $vals = [];
                if (is_array($value)) {
                    foreach ($value as $v) {
                        if (is_array($v) && array_key_exists('value', $v)) {
                            $vals[] = $v['value'];
                        } else {
                            $vals[] = $v;
                        }
                    }
                } else {
                    $vals[] = $value;
                }

                $fieldValue->json_value = $vals;
                break;
            case 'json':
                $fieldValue->json_value = is_array($value) ? $value : [$value];
                break;
            case 'media':
                $identifiers = is_array($value) ? $value : [$value];

                // Convert UUIDs to numeric IDs (keep numeric IDs as-is)
                $mediaIds = [];
                foreach ($identifiers as $identifier) {
                    if (empty($identifier)) {
                        continue;
                    }
                    if (is_numeric($identifier)) {
                        $mediaIds[] = (int) $identifier;
                    } else {
                        $asset = \App\Models\Asset::where('uuid', $identifier)->first();
                        if ($asset) {
                            $mediaIds[] = $asset->id;
                        }
                    }
                }

                // Remove duplicates & reindex
                $mediaIds = array_values(array_unique($mediaIds));

                // Store resolved IDs for easier querying later
                $fieldValue->json_value = $mediaIds;
                $fieldValue->save();

                $this->handleMediaRelations($fieldValue, $mediaIds);
                return;
            case 'relation':
                $identifiers = is_array($value) ? $value : [$value];

                // Convert UUIDs to numeric content_entry IDs
                $relIds = [];
                foreach ($identifiers as $identifier) {
                    if (empty($identifier)) {
                        continue;
                    }
                    if (is_numeric($identifier)) {
                        $relIds[] = (int) $identifier;
                    } else {
                        $entry = \App\Models\ContentEntry::where('uuid', $identifier)->first();
                        if ($entry) {
                            $relIds[] = $entry->id;
                        }
                    }
                }

                $relIds = array_values(array_unique($relIds));

                $fieldValue->json_value = $relIds;
                $fieldValue->save();
                $this->handleRelationFields($fieldValue, $relIds);
                return;
            case 'password':
                if ($value) {
                    $fieldValue->text_value = Hash::make($value);
                }
                break;
            default:
                // text, longtext, richtext, email, slug, color, time etc.
                $fieldValue->text_value = $value;
        }

        $fieldValue->save();
    }

    protected function handleMediaRelations($fieldValue, $mediaIds)
    {
        if (empty($mediaIds)) {
            return;
        }

        $fieldValue->mediaRelations()->delete();

        foreach ($mediaIds as $idx => $mediaId) {
            $fieldValue->mediaRelations()->create([
                'asset_id'   => $mediaId,
                'sort_order' => $idx,
            ]);
        }
    }

    protected function handleRelationFields($fieldValue, $relationIds)
    {
        if (empty($relationIds)) {
            return;
        }

        $relationIds = is_array($relationIds) ? $relationIds : [$relationIds];

        $fieldValue->valueRelations()->delete();

        foreach ($relationIds as $idx => $relId) {
            $fieldValue->valueRelations()->create([
                'related_id'   => $relId,
                'related_type' => ContentEntry::class,
                'sort_order'   => $idx,
            ]);
        }
    }
} 