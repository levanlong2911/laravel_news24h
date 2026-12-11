<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class AiPhaseSeeder extends Seeder
{
    private const DATA_FILES = __DIR__.'/data/ai_phases*.php';

    /** @var array<string, list<string>> the columns that name a row of the table beside its id: one name, one id */
    private const NAMED_BY = [
        'ai_json_schemas' => ['namespace', 'schema_key', 'version'],
        'ai_phase_schemas' => ['phase_id', 'role', 'slot_key'],
    ];

    /** @var array<string, list<string>> the columns a stored row of the table holds as the data files give them: a published row is never changed */
    private const KEPT_AS_GIVEN = [
        'ai_json_schemas' => ['namespace', 'schema_key', 'version', 'schema_sha256', 'schema_content'],
        'ai_phase_schemas' => ['phase_id', 'schema_id', 'role', 'slot_key', 'data_pointer', 'validation_mode', 'is_required'],
    ];

    public function run(): void
    {
        /** @var array{schemas: list<array<string, mixed>>, phases: list<array<string, mixed>>, links: list<array<string, mixed>>} $data */
        $data = ['schemas' => [], 'phases' => [], 'links' => []];

        foreach ($this->dataFiles() as $file) {
            $data = array_merge_recursive($data, require $file);
        }

        $categories =$this->categoryIds(array_values(array_unique(array_column($data['phases'], 'category'))));

        DB::transaction(function () use ($data, $categories): void {
            foreach ($data['schemas'] as $row) {
                $this->createIfMissing('ai_json_schemas', $row, "schema {$row['namespace']}/{$row['schema_key']}@{$row['version']}");
            }

            // Before the inserts: a new current revision hits ai_phases_current_key_unique while the old one is current.
            $this->demoteSuperseded($data['phases']);

            foreach ($this->basesFirst($data['phases']) as $row) {
                $slug = $row['category'];
                unset($row['category']);
                $this->placePhase($categories[$slug], $row, "phase {$slug}/{$row['phase_code']} rev {$row['revision']}");
            }

            foreach ($data['links'] as $row) {
                $this->createIfMissing('ai_phase_schemas', $row, "link {$row['phase_id']} {$row['role']}/{$row['slot_key']}");
            }

            $this->assertOneCurrentPerPhase();
        });
    }

    /** @return list<string> the data files this seeder loads, in load order: every ai_phases*.php of data/ in natural order */
    protected function dataFiles(): array
    {
        $files = glob(self::DATA_FILES) ?: [];
        natsort($files);

        return array_values($files);
    }

    /**
     * @param list<string> $slugs
     * @return array<string, string>
     */
    private function categoryIds(array $slugs): array
    {
        $ids = [];

        foreach ($slugs as $slug) {
            $matches = DB::table('categories')->where('slug', $slug)->pluck('id');

            if ($matches->count() !== 1) {
                throw new RuntimeException("Category slug {$slug} matches {$matches->count()} rows instead of exactly one. Nothing was written.");
            }

            $ids[$slug] = (string) $matches->first();
        }

        return $ids;
    }

    /**
     * @param array<string, mixed> $row a phase revision of the data files: a stored one stays as it is; a new one takes over as current only from a lower revision, which stays published as history, and below the current revision it is stored as history itself; a new one based on a revision this database does not hold is stored without that link
     *
     * @throws RuntimeException when the data files give a hash that is not the hash of their text, or the table holds this revision under another id, hash or text, or this id under another revision
     */
    private function placePhase(string $category, array $row, string $label): void
    {
        if (hash('sha256', (string) $row['prompt_content']) !== (string) $row['content_sha256']) {
            throw new RuntimeException("{$label} ({$row['id']}): the content_sha256 the data files give is not the hash of the prompt_content they give. Nothing was written.");
        }

        $phase = fn () => DB::table('ai_phases')->where('category_id', $category)->where('workflow_code', $row['workflow_code'])->where('phase_code', $row['phase_code']);
        $sameRevision = $phase()->where('revision', $row['revision'])->first(['id', 'prompt_content', 'content_sha256']);
        $sameId = DB::table('ai_phases')->where('id', $row['id'])->exists();

        if ($sameRevision !== null ? ((string) $sameRevision->id !== (string) $row['id'] || (string) $sameRevision->content_sha256 !== (string) $row['content_sha256']) : $sameId) {
            throw new RuntimeException("{$label} ({$row['id']}) conflicts with the stored row of that revision or id. Nothing was written.");
        }

        if ($sameRevision !== null && (string) $sameRevision->prompt_content !== (string) $row['prompt_content']) {
            throw new RuntimeException("{$label} ({$row['id']}) conflicts with the stored row of that revision: its prompt_content is not the one the data files give. Nothing was written.");
        }

        if ($sameRevision === null && $row['is_current']) {
            $current = $phase()->where('is_current', true)->first(['id', 'revision']);

            if ($current !== null && (int) $current->revision > (int) $row['revision']) {
                $row['is_current'] = 0;
                $label .= " (history, rev {$current->revision} stays current)";
            } elseif ($current !== null) {
                DB::table('ai_phases')->where('id', $current->id)->update(['is_current' => false]);
            }
        }

        if ($sameRevision === null && $row['based_on_id'] !== null && ! DB::table('ai_phases')->where('id', $row['based_on_id'])->exists()) {
            $row['based_on_id'] = null;
            $label .= ' (the revision it is based on is not on this database: stored without that link)';
        }

        $this->createIfMissing('ai_phases', ['category_id' => $category] + $row, $label);
    }

    /**
     * @param list<array<string, mixed>> $phases the phase revisions of every data file, in the order the files load
     * @return list<array<string, mixed>> the same revisions, each after the revision of the data files it is based on, so a file that loads before the file of its base still finds that base stored; the order is otherwise kept
     */
    private function basesFirst(array $phases): array
    {
        $ordered = [];
        $waiting = $phases;

        while ($waiting !== []) {
            $ids = array_column($waiting, 'id');
            $ready = array_filter($waiting, static fn (array $row): bool => $row['based_on_id'] === $row['id'] || ! in_array($row['based_on_id'], $ids, true));

            if ($ready === []) {
                return [...$ordered, ...$waiting];
            }

            $ordered = [...$ordered, ...array_values($ready)];
            $waiting = array_values(array_diff_key($waiting, $ready));
        }

        return $ordered;
    }

    /**
     * @param array<string, mixed> $row a row of the data files: created when neither its id nor its name is stored, kept when the stored row holds what it gives
     *
     * @throws RuntimeException when its name is stored under another id, or the row of its id holds another value of a column the data files give: nothing is written, nothing is renamed or overwritten
     */
    private function createIfMissing(string $table, array $row, string $label): void
    {
        $stored = DB::table($table)->where('id', $row['id'])->first();
        $namedBy = self::NAMED_BY[$table] ?? [];

        if ($namedBy !== []) {
            $named = DB::table($table)->where(array_intersect_key($row, array_flip($namedBy)))->value('id');

            if ($named !== null && (string) $named !== (string) $row['id']) {
                throw new RuntimeException("{$label} ({$row['id']}) conflicts with the stored row {$named} of the same ".implode(', ', $namedBy).'. Nothing was written.');
            }
        }

        if ($stored !== null) {
            foreach (self::KEPT_AS_GIVEN[$table] ?? [] as $column) {
                if ((string) $stored->{$column} !== (string) $row[$column]) {
                    throw new RuntimeException("{$label} ({$row['id']}) conflicts with the stored row of that id: its {$column} is not the one the data files give. Nothing was written.");
                }
            }
        }

        $created = $stored === null;

        if ($created) {
            DB::table($table)->insert($row);
        }

        $this->command->info(sprintf('%-7s %s', $created ? 'created' : 'kept', $label));
    }

    /**
     * A database seeded earlier still marks as current a revision the data file has replaced. Only the flag
     * moves, as a publish does: the revision itself stays, and a revision the file does not know is left alone.
     *
     * @param list<array<string, mixed>> $phases
     */
    private function demoteSuperseded(array $phases): void
    {
        $superseded = array_column(array_filter($phases, static fn (array $row): bool => ! $row['is_current']), 'id');

        foreach (DB::table('ai_phases')->whereIn('id', $superseded)->where('is_current', true)->get(['id', 'phase_code', 'revision']) as $row) {
            DB::table('ai_phases')->where('id', $row->id)->update(['is_current' => false]);
            $this->command->info(sprintf('%-7s phase %s rev %d', 'demoted', $row->phase_code, $row->revision));
        }
    }

    private function assertOneCurrentPerPhase(): void
    {
        $doubled = DB::table('ai_phases')->where('is_current', true)
            ->groupBy('category_id', 'workflow_code', 'phase_code')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('phase_code');

        if ($doubled->isNotEmpty()) {
            throw new RuntimeException('More than one current revision for: '.$doubled->implode(', ').'. Nothing was written.');
        }
    }
}
