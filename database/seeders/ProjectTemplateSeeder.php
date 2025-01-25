<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\ProjectTemplate;

class ProjectTemplateSeeder extends Seeder
{
    public function run(): void
    {
        $path = resource_path('data/project_templates.json');
        if (!file_exists($path)) {
            return;
        }

        $templates = json_decode(file_get_contents($path), true) ?? [];

        foreach ($templates as $tpl) {
            if (empty($tpl['slug'])) {
                continue;
            }

            ProjectTemplate::updateOrCreate(
                ['slug' => $tpl['slug']],
                [
                    'name' => $tpl['name'] ?? $tpl['slug'],
                    'description' => $tpl['description'] ?? null,
                    'has_demo_data' => $tpl['has_demo_data'] ?? false,
                    'data' => $tpl,
                ]
            );
        }
    }
} 