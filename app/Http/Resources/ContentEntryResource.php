<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;
use App\Http\Resources\AssetResource;

class ContentEntryResource extends JsonResource
{
    public function toArray($request)
    {
        $data = [
            'uuid'         => $this->uuid,
            'locale'       => $this->locale,
            'published_at' => $this->published_at?->toIso8601String(),
            'fields'       => $this->formatFields(),
        ];

        if ($request->has('timestamps')) {
            $data['created_at'] = $this->created_at?->toIso8601String();
            $data['updated_at'] = $this->updated_at?->toIso8601String();
        }

        return $data;
    }

    private function formatFields(): array
    {
        $fields = [];
        foreach ($this->fieldValues as $value) {
            $fieldName = $value->field->name ?? 'field_'.$value->field_id;
            // Skip if field should be hidden in API
            if ($value->field && isset($value->field->options['hiddenInAPI']) && $value->field->options['hiddenInAPI']) {
                continue;
            }

            // Skip if the field type is password
            if ($value->field && $value->field->type === 'password') {
                continue;
            }

            $isRepeatable = false;
            if ($value->field && isset($value->field->options['repeatable'])) {
                $isRepeatable = (bool) $value->field->options['repeatable'];
            }

            $val = $this->extractValue($value);

            if ($isRepeatable) {
                if (!isset($fields[$fieldName])) {
                    $fields[$fieldName] = [];
                }
                $fields[$fieldName][] = $val;
            } else {
                $fields[$fieldName] = $val;
            }
        }
        return $fields;
    }

    private function extractValue($value)
    {
        $field = $value->field;

        if ($field && $field->type === 'media') {
            $assets = $value->mediaRelations
                ->sortBy('sort_order')
                ->pluck('asset')
                ->filter()
                ->values();

            return AssetResource::collection($assets);
        }

        if ($field && $field->type === 'date') {
            $isRange = isset($field->options['mode']) && $field->options['mode'] === 'range';
            $includeTime = isset($field->options['includeTime']) && $field->options['includeTime'];

            if ($isRange) {
                $start = $includeTime ? $value->datetime_value : $value->date_value;
                $end   = $includeTime ? $value->datetime_value_end : $value->date_value_end;

                return [
                    'start' => $start ? $start : null,
                    'end'   => $end ? $end : null,
                ];
            } else {
                $single = $includeTime ? $value->datetime_value : $value->date_value;
                return $single ? $single : null;
            }
        }

        if ($field && $field->type === 'relation') {
            $relatedEntries = $value->valueRelations
                ->sortBy('sort_order')
                ->pluck('related')
                ->filter()
                ->values();

            if ($relatedEntries->isEmpty()) {
                return null;
            }

            $isMultiple = isset($field->options['relation']['type']) && $field->options['relation']['type'] == 2;

            if ($isMultiple) {
                return ContentEntryResource::collection($relatedEntries);
            }

            return new ContentEntryResource($relatedEntries->first());
        }

        return $value->text_value
            ?? $value->number_value
            ?? $value->boolean_value
            ?? $value->date_value
            ?? $value->datetime_value
            ?? $value->json_value
            ?? null;
    }
} 