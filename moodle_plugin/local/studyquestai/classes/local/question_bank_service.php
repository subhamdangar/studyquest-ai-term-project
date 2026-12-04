<?php
/**
 * Persistent Question Bank service (Step 6) for StudyQuest AI.
 *
 * Handles:
 *   - Document registration, SHA-256 deduplication, version increment & Moodle file archiving
 *   - Course-specific canonical topic/subtopic resolution + original label audit logging
 *   - Order-independent question fingerprinting & immutable version management
 *   - Transactional, idempotent storage of ALL validated questions & validation history
 *   - Multi-filter question retrieval with role-based answer key filtering
 *   - Lifecycle status management (active, quarantined, retired)
 *
 * @package    local_studyquestai
 */

namespace local_studyquestai\local;

defined('MOODLE_INTERNAL') || die();

class question_bank_service {

    public const VALID_STATUSES = ['active', 'quarantined', 'retired'];

    /**
     * Normalize text deterministically (NFC + collapsed whitespace + lowercase).
     * Matches Python `normalize_fingerprint_text()` character-for-character.
     *
     * @param string $text
     * @return string
     */
    public static function normalize_text(string $text): string {
        if (class_exists('\Normalizer')) {
            $normalized = \Normalizer::normalize($text, \Normalizer::FORM_C);
            if ($normalized !== false) {
                $text = $normalized;
            }
        }
        $text = preg_replace('/\s+/u', ' ', trim($text));
        return mb_strtolower($text ?? '', 'UTF-8');
    }

    /**
     * Compute deterministic SHA-256 content fingerprint independent of option order.
     * Matches Python `compute_question_fingerprint()`.
     *
     * @param string $question_text
     * @param array  $options
     * @param int    $correct_index
     * @return string 64-char hex digest
     */
    public static function compute_content_fingerprint(
        string $question_text,
        array $options,
        int $correct_index
    ): string {
        $norm_q = self::normalize_text($question_text);
        $norm_opts = [];
        foreach ($options as $opt) {
            $norm_opts[] = self::normalize_text((string)$opt);
        }
        $correct_text = (isset($options[$correct_index]))
            ? self::normalize_text((string)$options[$correct_index])
            : '';

        // Binary/UTF-8 byte-order sort matches Python's `sorted(list[str])`.
        $sorted_opts = $norm_opts;
        sort($sorted_opts, SORT_STRING);

        $canonical = json_encode(
            [$norm_q, $sorted_opts, $correct_text],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
        return hash('sha256', $canonical);
    }

    /**
     * Build conservative canonical topic lookup key without over-merging distinct concepts.
     *
     * @param string $label
     * @return string
     */
    public static function build_canonical_topic_key(string $label): string {
        $s = self::normalize_text($label);
        $s = str_replace(['&', '_'], [' and ', ' '], $s);
        $s = preg_replace('/\s*[-–—]\s*/u', '-', $s);
        $s = preg_replace('/\s+/u', ' ', trim($s));
        return $s ?? '';
    }

    /**
     * Conservative singular/plural equivalence check on cleaned topic keys.
     * Never merges numbers, short tokens (<4 chars), or meaningfully distinct words.
     *
     * @param string $key_a
     * @param string $key_b
     * @return bool
     */
    protected static function are_conservatively_equivalent_topics(string $key_a, string $key_b): bool {
        if ($key_a === '' || $key_b === '') {
            return false;
        }
        if ($key_a === $key_b) {
            return true;
        }
        // Normalize hyphen vs space only (e.g. "k-means clustering" == "k means clustering").
        $sp_a = str_replace('-', ' ', $key_a);
        $sp_b = str_replace('-', ' ', $key_b);
        if ($sp_a === $sp_b) {
            return true;
        }
        // Conservative trailing 's' equivalence when trailing words have length >= 5
        // (e.g. "decision tree" vs "decision trees", never "bias" vs "biases" ambiguity or parts).
        $words_a = explode(' ', $sp_a);
        $words_b = explode(' ', $sp_b);
        if (count($words_a) !== count($words_b)) {
            return false;
        }
        $diffs = 0;
        for ($i = 0; $i < count($words_a); $i++) {
            $wa = $words_a[$i];
            $wb = $words_b[$i];
            if ($wa === $wb) {
                continue;
            }
            $diffs++;
            if ($diffs > 1) {
                return false;
            }
            if (preg_match('/\d/', $wa) || preg_match('/\d/', $wb)) {
                return false;
            }
            $longer = (strlen($wa) >= strlen($wb)) ? $wa : $wb;
            $shorter = (strlen($wa) >= strlen($wb)) ? $wb : $wa;
            if (strlen($shorter) < 4) {
                return false;
            }
            if ($longer !== $shorter . 's') {
                return false;
            }
        }
        return $diffs === 1;
    }

    /**
     * Resolve or create course-specific canonical topic and subtopic IDs,
     * preserving original labels in `studyquestai_topic_aliases`.
     *
     * @param int      $course_id
     * @param string   $raw_topic
     * @param string   $raw_subtopic
     * @param int|null $document_id
     * @return array {topic_id: int|null, subtopic_id: int|null, canonical_topic: string, canonical_subtopic: string}
     */
    public static function resolve_course_topics(
        int $course_id,
        string $raw_topic,
        string $raw_subtopic,
        ?int $document_id = null
    ): array {
        $raw_topic = trim($raw_topic);
        $raw_subtopic = trim($raw_subtopic);

        $topic_rec = null;
        if ($raw_topic !== '') {
            $topic_rec = self::resolve_single_topic_node(
                $course_id,
                $raw_topic,
                'topic',
                0,
                $document_id
            );
        }

        $subtopic_rec = null;
        if ($raw_subtopic !== '' && $topic_rec) {
            $subtopic_rec = self::resolve_single_topic_node(
                $course_id,
                $raw_subtopic,
                'subtopic',
                (int)$topic_rec->id,
                $document_id
            );
        }

        return [
            'topic_id'           => $topic_rec ? (int)$topic_rec->id : null,
            'subtopic_id'        => $subtopic_rec ? (int)$subtopic_rec->id : null,
            'canonical_topic'    => $topic_rec ? $topic_rec->canonical_name : $raw_topic,
            'canonical_subtopic' => $subtopic_rec ? $subtopic_rec->canonical_name : $raw_subtopic,
        ];
    }

    /**
     * Resolve a single topic or subtopic within (course, level, parent_topicid).
     */
    protected static function resolve_single_topic_node(
        int $course_id,
        string $raw_label,
        string $level,
        int $parent_topicid,
        ?int $document_id
    ): \stdClass {
        global $DB;

        $norm_key = self::build_canonical_topic_key($raw_label);
        if ($norm_key === '') {
            $norm_key = 'general';
            $raw_label = 'General';
        }
        // Keep key safely within char(255).
        $norm_key_db = mb_substr($norm_key, 0, 255, 'UTF-8');
        $raw_label_db = mb_substr($raw_label, 0, 255, 'UTF-8');

        // 1. Exact alias hit for this course + level + parent.
        $alias = $DB->get_record('studyquestai_topic_aliases', [
            'courseid'       => $course_id,
            'level'          => $level,
            'parent_topicid' => $parent_topicid,
            'normalized_key' => $norm_key_db,
        ]);
        if ($alias) {
            $topic = $DB->get_record('studyquestai_topics', ['id' => $alias->topicid]);
            if ($topic) {
                return $topic;
            }
        }

        // 2. Exact canonical_key hit in studyquestai_topics.
        $existing = $DB->get_record('studyquestai_topics', [
            'courseid'       => $course_id,
            'level'          => $level,
            'parent_topicid' => $parent_topicid,
            'canonical_key'  => $norm_key_db,
        ]);
        if ($existing) {
            self::record_topic_alias(
                $course_id,
                (int)$existing->id,
                $level,
                $parent_topicid,
                $raw_label_db,
                $norm_key_db,
                $document_id,
                'exact_canonical'
            );
            return $existing;
        }

        // 3. Conservative equivalence match among existing sibling nodes at SAME level + parent.
        $siblings = $DB->get_records('studyquestai_topics', [
            'courseid'       => $course_id,
            'level'          => $level,
            'parent_topicid' => $parent_topicid,
        ], 'id ASC');
        foreach ($siblings as $sib) {
            if (self::are_conservatively_equivalent_topics($norm_key_db, $sib->canonical_key)) {
                self::record_topic_alias(
                    $course_id,
                    (int)$sib->id,
                    $level,
                    $parent_topicid,
                    $raw_label_db,
                    $norm_key_db,
                    $document_id,
                    'conservative_normalized'
                );
                return $sib;
            }
        }

        // 4. Create new canonical topic node (race-safe).
        $now = time();
        $rec = new \stdClass();
        $rec->courseid       = $course_id;
        $rec->canonical_name = $raw_label_db;
        $rec->canonical_key  = $norm_key_db;
        $rec->parent_topicid = $parent_topicid;
        $rec->level          = $level;
        $rec->timecreated    = $now;
        $rec->timemodified   = $now;

        try {
            $rec->id = $DB->insert_record('studyquestai_topics', $rec);
        } catch (\dml_write_exception $e) {
            // Concurrent insert won the unique constraint — re-fetch idempotently.
            $rec = $DB->get_record('studyquestai_topics', [
                'courseid'       => $course_id,
                'level'          => $level,
                'parent_topicid' => $parent_topicid,
                'canonical_key'  => $norm_key_db,
            ], '*', MUST_EXIST);
        }

        self::record_topic_alias(
            $course_id,
            (int)$rec->id,
            $level,
            $parent_topicid,
            $raw_label_db,
            $norm_key_db,
            $document_id,
            'created'
        );

        return $rec;
    }

    /**
     * Record original raw label -> canonical topic ID mapping idempotently.
     */
    protected static function record_topic_alias(
        int $course_id,
        int $topic_id,
        string $level,
        int $parent_topicid,
        string $raw_label,
        string $normalized_key,
        ?int $document_id,
        string $match_method
    ): void {
        global $DB;

        $exists = $DB->record_exists('studyquestai_topic_aliases', [
            'courseid'       => $course_id,
            'level'          => $level,
            'parent_topicid' => $parent_topicid,
            'normalized_key' => $normalized_key,
        ]);
        if ($exists) {
            return;
        }

        $alias = new \stdClass();
        $alias->courseid       = $course_id;
        $alias->topicid        = $topic_id;
        $alias->level          = $level;
        $alias->parent_topicid = $parent_topicid;
        $alias->raw_label      = $raw_label;
        $alias->normalized_key = $normalized_key;
        $alias->documentid     = $document_id;
        $alias->match_method   = $match_method;
        $alias->timecreated    = time();

        try {
            $DB->insert_record('studyquestai_topic_aliases', $alias);
        } catch (\dml_write_exception $e) {
            // Safe ignore on concurrent duplicate alias write.
        }
    }

    /**
     * Register or reuse source document by SHA-256 hash and archive exact PDF version
     * inside Moodle's file storage (`local_studyquestai/source_pdf`).
     *
     * @param int         $course_id
     * @param int         $folder_id
     * @param string      $filename
     * @param string      $contenthash  64-char SHA-256 hex digest
     * @param int         $filesize
     * @param string|null $pdf_base64   Optional base64 PDF payload if not found in mod_folder
     * @return array {document: stdClass, created: bool, version_incremented: bool}
     */
    public static function register_or_get_document(
        int $course_id,
        int $folder_id,
        string $filename,
        string $contenthash,
        int $filesize = 0,
        ?string $pdf_base64 = null
    ): array {
        global $DB;

        $filename = trim($filename) !== '' ? mb_substr(trim($filename), 0, 255, 'UTF-8') : 'document.pdf';
        $contenthash = strtolower(trim($contenthash));
        if (!preg_match('/^[a-f0-9]{64}$/', $contenthash)) {
            throw new \InvalidArgumentException('content_hash must be a valid 64-char SHA-256 hex digest', 400);
        }

        $now = time();
        $existing = $DB->get_record('studyquestai_documents', [
            'courseid'    => $course_id,
            'contenthash' => $contenthash,
        ]);

        if ($existing) {
            $changed = false;
            if ($folder_id > 0 && (int)$existing->folderid === 0) {
                $existing->folderid = $folder_id;
                $changed = true;
            }
            if (empty($existing->moodle_fileid)) {
                $archived = self::archive_source_pdf($existing, $course_id, $folder_id, $filename, $pdf_base64);
                if ($archived) {
                    $existing->moodle_fileid       = $archived->get_id();
                    $existing->moodle_pathnamehash = $archived->get_pathnamehash();
                    $existing->source_contextid    = $archived->get_contextid();
                    $existing->source_filearea     = $archived->get_filearea();
                    $existing->source_itemid       = $archived->get_itemid();
                    $changed = true;
                }
            }
            if ($changed) {
                $existing->timemodified = $now;
                $DB->update_record('studyquestai_documents', $existing);
            }
            return [
                'document'            => $existing,
                'created'             => false,
                'version_incremented' => false,
            ];
        }

        // Check for previous versions of the same logical document in this course/folder/filename.
        $prev_params = ['courseid' => $course_id, 'filename' => $filename];
        $folder_sql = ($folder_id > 0) ? ' AND folderid = :folderid' : '';
        if ($folder_id > 0) {
            $prev_params['folderid'] = $folder_id;
        }
        $prev_versions = $DB->get_records_select(
            'studyquestai_documents',
            "courseid = :courseid AND filename = :filename $folder_sql",
            $prev_params,
            'doc_version DESC, id DESC',
            '*',
            0,
            1
        );
        $prev = $prev_versions ? reset($prev_versions) : null;
        $next_ver = $prev ? ((int)$prev->doc_version + 1) : 1;

        if ($prev) {
            $DB->execute(
                "UPDATE {studyquestai_documents} SET is_latest = 0, timemodified = ? WHERE courseid = ? AND filename = ?"
                . ($folder_id > 0 ? " AND folderid = ?" : ""),
                $folder_id > 0 ? [$now, $course_id, $filename, $folder_id] : [$now, $course_id, $filename]
            );
        }

        $doc = new \stdClass();
        $doc->courseid            = $course_id;
        $doc->folderid            = $folder_id;
        $doc->filename            = $filename;
        $doc->contenthash         = $contenthash;
        $doc->filesize            = $filesize;
        $doc->doc_version         = $next_ver;
        $doc->parent_documentid   = $prev ? (int)$prev->id : null;
        $doc->moodle_fileid       = null;
        $doc->moodle_pathnamehash = null;
        $doc->source_contextid    = null;
        $doc->source_filearea     = 'source_pdf';
        $doc->source_itemid       = null;
        $doc->is_latest           = 1;
        $doc->timecreated         = $now;
        $doc->timemodified        = $now;

        try {
            $doc->id = $DB->insert_record('studyquestai_documents', $doc);
        } catch (\dml_write_exception $e) {
            // Concurrent transaction inserted the exact same (courseid, contenthash).
            $existing = $DB->get_record('studyquestai_documents', [
                'courseid'    => $course_id,
                'contenthash' => $contenthash,
            ], '*', MUST_EXIST);
            return [
                'document'            => $existing,
                'created'             => false,
                'version_incremented' => false,
            ];
        }

        $archived = self::archive_source_pdf($doc, $course_id, $folder_id, $filename, $pdf_base64);
        if ($archived) {
            $doc->moodle_fileid       = $archived->get_id();
            $doc->moodle_pathnamehash = $archived->get_pathnamehash();
            $doc->source_contextid    = $archived->get_contextid();
            $doc->source_filearea     = $archived->get_filearea();
            $doc->source_itemid       = $archived->get_itemid();
            $DB->update_record('studyquestai_documents', $doc);
        }

        return [
            'document'            => $doc,
            'created'             => true,
            'version_incremented' => ($prev !== null),
        ];
    }

    /**
     * Archive exact PDF bytes into `local_studyquestai/source_pdf` using either
     * supplied base64 payload or by copying the matching file from `mod_folder/content`.
     */
    protected static function archive_source_pdf(
        \stdClass $doc,
        int $course_id,
        int $folder_id,
        string $filename,
        ?string $pdf_base64 = null
    ): ?\stored_file {
        $fs = get_file_storage();
        $coursecontext = \context_course::instance($course_id);

        $existing_archived = $fs->get_file(
            $coursecontext->id,
            'local_studyquestai',
            'source_pdf',
            (int)$doc->id,
            '/',
            $filename
        );
        if ($existing_archived) {
            return $existing_archived;
        }

        $filerecord = [
            'contextid' => $coursecontext->id,
            'component' => 'local_studyquestai',
            'filearea'  => 'source_pdf',
            'itemid'    => (int)$doc->id,
            'filepath'  => '/',
            'filename'  => $filename,
        ];

        // 1. Copy from Moodle mod_folder if present and matching hash/filename.
        if ($folder_id > 0) {
            try {
                $modcontext = \context_module::instance($folder_id, IGNORE_MISSING);
                if ($modcontext) {
                    $folder_files = $fs->get_area_files(
                        $modcontext->id,
                        'mod_folder',
                        'content',
                        0,
                        'filename',
                        false
                    );
                    foreach ($folder_files as $f) {
                        $fname = $f->get_filename();
                        if ($fname === 'AI_Study_Notes.pdf' || $fname === 'AI_Study_Notes.md') {
                            continue;
                        }
                        $sha256 = hash('sha256', $f->get_content());
                        if ($sha256 === $doc->contenthash) {
                            return $fs->create_file_from_storedfile($filerecord, $f);
                        }
                    }
                }
            } catch (\Throwable $e) {
                debugging("StudyQuest AI: could not copy source PDF from folder: " . $e->getMessage(), DEBUG_DEVELOPER);
            }
        }

        // 2. Archive from explicit base64 PDF payload if provided.
        if ($pdf_base64 !== null && $pdf_base64 !== '') {
            $raw_bytes = base64_decode($pdf_base64, true);
            if ($raw_bytes !== false && hash('sha256', $raw_bytes) === $doc->contenthash) {
                return $fs->create_file_from_string($filerecord, $raw_bytes);
            }
        }

        return null;
    }

    /**
     * Persist ALL unique validated questions, immutable versions, validation records,
     * topic mappings, and document provenance inside a single delegated transaction.
     *
     * @param array $payload
     * @return array
     */
    public static function persist_question_batch(array $payload): array {
        global $DB;

        $course_id   = (int)($payload['course_id'] ?? 0);
        $folder_id   = (int)($payload['folder_id'] ?? 0);
        $filename    = (string)($payload['filename'] ?? 'document.pdf');
        $contenthash = (string)($payload['content_hash'] ?? '');
        $filesize    = (int)($payload['filesize'] ?? 0);
        $pdf_base64  = isset($payload['pdf_base64']) ? (string)$payload['pdf_base64'] : null;
        $questions   = $payload['questions'] ?? [];

        if ($course_id <= 0 || $contenthash === '' || !is_array($questions)) {
            throw new \InvalidArgumentException('course_id, content_hash, and questions array are required', 400);
        }

        $transaction = $DB->start_delegated_transaction();

        try {
            $doc_result = self::register_or_get_document(
                $course_id,
                $folder_id,
                $filename,
                $contenthash,
                $filesize,
                $pdf_base64
            );
            $doc = $doc_result['document'];

            $persisted = [];
            $counts = [
                'questions_created'  => 0,
                'questions_reused'   => 0,
                'versions_created'   => 0,
                'versions_reused'    => 0,
            ];

            $now = time();

            foreach ($questions as $idx => $item) {
                if (!is_array($item)) {
                    throw new \InvalidArgumentException("Question at index $idx must be an object", 400);
                }
                $qtext   = trim((string)($item['question'] ?? ''));
                $options = $item['options'] ?? [];
                $correct = isset($item['correct']) ? (int)$item['correct'] : -1;

                if ($qtext === '' || !is_array($options) || count($options) !== 4 || $correct < 0 || $correct > 3) {
                    throw new \InvalidArgumentException("Invalid question structure at index $idx", 400);
                }

                $options_clean = array_map(static function ($o) {
                    return (string)$o;
                }, array_values($options));

                $norm_topic    = trim((string)($item['topic'] ?? 'General'));
                $norm_subtopic = trim((string)($item['subtopic'] ?? 'General'));
                $raw_topic     = trim((string)($item['raw_topic'] ?? $norm_topic));
                $raw_subtopic  = trim((string)($item['raw_subtopic'] ?? $norm_subtopic));

                // Record canonical topic/subtopic plus preserve raw labels for auditability.
                $topic_info = self::resolve_course_topics($course_id, $norm_topic, $norm_subtopic, (int)$doc->id);
                if ($raw_topic !== '' && $raw_topic !== $norm_topic && $topic_info['topic_id']) {
                    $raw_tkey = mb_substr(self::build_canonical_topic_key($raw_topic), 0, 255, 'UTF-8');
                    if ($raw_tkey !== '') {
                        self::record_topic_alias(
                            $course_id,
                            (int)$topic_info['topic_id'],
                            'topic',
                            0,
                            mb_substr($raw_topic, 0, 255, 'UTF-8'),
                            $raw_tkey,
                            (int)$doc->id,
                            'doc_normalized'
                        );
                    }
                }
                if ($raw_subtopic !== '' && $raw_subtopic !== $norm_subtopic && $topic_info['subtopic_id'] && $topic_info['topic_id']) {
                    $raw_skey = mb_substr(self::build_canonical_topic_key($raw_subtopic), 0, 255, 'UTF-8');
                    if ($raw_skey !== '') {
                        self::record_topic_alias(
                            $course_id,
                            (int)$topic_info['subtopic_id'],
                            'subtopic',
                            (int)$topic_info['topic_id'],
                            mb_substr($raw_subtopic, 0, 255, 'UTF-8'),
                            $raw_skey,
                            (int)$doc->id,
                            'doc_normalized'
                        );
                    }
                }

                $fingerprint = self::compute_content_fingerprint($qtext, $options_clean, $correct);
                $was_selected = !empty($item['was_selected']) ? 1 : 0;
                $quality_score = isset($item['quality_score']) && is_numeric($item['quality_score'])
                    ? round((float)$item['quality_score'], 2)
                    : null;
                $explanation = (string)($item['explanation'] ?? '');
                $qtype       = mb_substr(trim((string)($item['question_type'] ?? 'conceptual')), 0, 50, 'UTF-8');
                $difficulty  = mb_substr(trim((string)($item['difficulty'] ?? 'medium')), 0, 20, 'UTF-8');
                $lo          = (string)($item['learning_objective'] ?? '');
                $chunk_id    = isset($item['chunk_id']) ? mb_substr((string)$item['chunk_id'], 0, 50, 'UTF-8') : null;
                $pages_json  = json_encode(array_values($item['pages'] ?? []));
                $options_json = json_encode($options_clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $correct_text = $options_clean[$correct];

                $explicit_qid = !empty($item['question_id']) ? (int)$item['question_id'] : 0;
                $qrec = null;
                if ($explicit_qid > 0) {
                    $qrec = $DB->get_record('studyquestai_questions', [
                        'id'       => $explicit_qid,
                        'courseid' => $course_id,
                    ]);
                }
                if (!$qrec) {
                    $qrec = $DB->get_record('studyquestai_questions', [
                        'courseid'            => $course_id,
                        'content_fingerprint' => $fingerprint,
                    ]);
                }

                $reused_question = false;
                $reused_version = false;

                if ($qrec) {
                    $reused_question = true;
                    $counts['questions_reused']++;

                    // Check whether the current version already represents identical content & metadata.
                    $curr_ver = $qrec->current_versionid
                        ? $DB->get_record('studyquestai_qversions', ['id' => $qrec->current_versionid])
                        : null;
                    $curr_fp = $curr_ver
                        ? self::compute_content_fingerprint(
                            (string)$curr_ver->question_text,
                            json_decode((string)$curr_ver->options_json, true) ?: [],
                            (int)$curr_ver->correct_index
                        )
                        : '';

                    $matches_existing = $curr_ver
                        && $curr_fp === $fingerprint
                        && (string)$curr_ver->explanation === $explanation
                        && (string)$curr_ver->question_type === $qtype
                        && (string)$curr_ver->difficulty === $difficulty
                        && (string)$curr_ver->learning_objective === $lo;

                    if ($matches_existing) {
                        $qver = $curr_ver;
                        $reused_version = true;
                        $counts['versions_reused']++;
                    } else {
                        $max_ver = (int)$DB->get_field_sql(
                            "SELECT COALESCE(MAX(version_num), 0) FROM {studyquestai_qversions} WHERE questionid = ?",
                            [$qrec->id]
                        );
                        $qver = self::insert_qversion(
                            (int)$qrec->id,
                            $max_ver + 1,
                            (int)$doc->id,
                            (int)$doc->doc_version,
                            $qtext,
                            $options_json,
                            $correct,
                            $correct_text,
                            $explanation,
                            $topic_info['canonical_topic'],
                            $topic_info['canonical_subtopic'],
                            $raw_topic,
                            $raw_subtopic,
                            $qtype,
                            $difficulty,
                            $lo,
                            $chunk_id,
                            $pages_json,
                            $quality_score,
                            $now
                        );
                        $counts['versions_created']++;

                        self::insert_validation_record((int)$qver->id, $item['validation'] ?? null, $quality_score, $now);

                        $qrec->current_versionid   = (int)$qver->id;
                        $qrec->content_fingerprint = $fingerprint;
                    }

                    if ($was_selected && !(int)$qrec->was_selected) {
                        $qrec->was_selected = 1;
                    }
                    if ($quality_score !== null) {
                        $qrec->quality_score = $quality_score;
                    }
                    if ($topic_info['topic_id']) {
                        $qrec->topicid = $topic_info['topic_id'];
                    }
                    if ($topic_info['subtopic_id']) {
                        $qrec->subtopicid = $topic_info['subtopic_id'];
                    }
                    $qrec->timemodified = $now;
                    $DB->update_record('studyquestai_questions', $qrec);
                } else {
                    // Brand new permanent question identity.
                    $qrec = new \stdClass();
                    $qrec->courseid            = $course_id;
                    $qrec->documentid          = (int)$doc->id;
                    $qrec->topicid             = $topic_info['topic_id'];
                    $qrec->subtopicid          = $topic_info['subtopic_id'];
                    $qrec->content_fingerprint = $fingerprint;
                    $qrec->status              = 'active';
                    $qrec->current_versionid   = null;
                    $qrec->was_selected        = $was_selected;
                    $qrec->quality_score       = $quality_score;
                    $qrec->timecreated         = $now;
                    $qrec->timemodified        = $now;
                    $qrec->id = $DB->insert_record('studyquestai_questions', $qrec);
                    $counts['questions_created']++;

                    $qver = self::insert_qversion(
                        (int)$qrec->id,
                        1,
                        (int)$doc->id,
                        (int)$doc->doc_version,
                        $qtext,
                        $options_json,
                        $correct,
                        $correct_text,
                        $explanation,
                        $topic_info['canonical_topic'],
                        $topic_info['canonical_subtopic'],
                        $raw_topic,
                        $raw_subtopic,
                        $qtype,
                        $difficulty,
                        $lo,
                        $chunk_id,
                        $pages_json,
                        $quality_score,
                        $now
                    );
                    $counts['versions_created']++;

                    $qrec->current_versionid = (int)$qver->id;
                    $DB->update_record('studyquestai_questions', $qrec);

                    self::insert_validation_record((int)$qver->id, $item['validation'] ?? null, $quality_score, $now);
                }

                // Upsert document provenance record for (documentid, questionid, qversionid).
                $prov = $DB->get_record('studyquestai_doc_questions', [
                    'documentid' => (int)$doc->id,
                    'questionid' => (int)$qrec->id,
                    'qversionid' => (int)$qver->id,
                ]);
                if ($prov) {
                    if ($was_selected && !(int)$prov->was_selected) {
                        $prov->was_selected = 1;
                        $DB->update_record('studyquestai_doc_questions', $prov);
                    }
                } else {
                    $prov = new \stdClass();
                    $prov->documentid        = (int)$doc->id;
                    $prov->questionid        = (int)$qrec->id;
                    $prov->qversionid        = (int)$qver->id;
                    $prov->was_selected      = $was_selected;
                    $prov->chunk_id          = $chunk_id;
                    $prov->source_pages_json = $pages_json;
                    $prov->assoc_status      = 'active';
                    $prov->timecreated       = $now;
                    $DB->insert_record('studyquestai_doc_questions', $prov);
                }

                $persisted[] = [
                    'input_index'         => $idx,
                    'question_id'         => (int)$qrec->id,
                    'qversion_id'         => (int)$qver->id,
                    'version_num'         => (int)$qver->version_num,
                    'document_id'         => (int)$doc->id,
                    'doc_version'         => (int)$doc->doc_version,
                    'topic_id'            => $topic_info['topic_id'],
                    'subtopic_id'         => $topic_info['subtopic_id'],
                    'canonical_topic'     => $topic_info['canonical_topic'],
                    'canonical_subtopic'  => $topic_info['canonical_subtopic'],
                    'content_fingerprint' => $fingerprint,
                    'status'              => $qrec->status,
                    'was_selected'        => (bool)$was_selected,
                    'reused_question'     => $reused_question,
                    'reused_version'      => $reused_version,
                ];
            }

            mastery_service::request_course($course_id, 'question_bank_change');
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            $transaction->rollback($e);
        }

        return [
            'status'   => 'ok',
            'document' => [
                'document_id'         => (int)$doc->id,
                'course_id'           => (int)$doc->courseid,
                'folder_id'           => (int)$doc->folderid,
                'filename'            => $doc->filename,
                'content_hash'        => $doc->contenthash,
                'doc_version'         => (int)$doc->doc_version,
                'parent_document_id'  => $doc->parent_documentid ? (int)$doc->parent_documentid : null,
                'moodle_file_id'      => $doc->moodle_fileid ? (int)$doc->moodle_fileid : null,
                'created'             => $doc_result['created'],
                'version_incremented' => $doc_result['version_incremented'],
            ],
            'counts'    => $counts,
            'questions' => $persisted,
        ];
    }

    /**
     * Insert an immutable question version row.
     */
    protected static function insert_qversion(
        int $question_id,
        int $version_num,
        int $document_id,
        int $doc_version,
        string $qtext,
        string $options_json,
        int $correct,
        string $correct_text,
        string $explanation,
        string $topic_label,
        string $subtopic_label,
        string $raw_topic_label,
        string $raw_subtopic_label,
        string $qtype,
        string $difficulty,
        string $lo,
        ?string $chunk_id,
        string $pages_json,
        ?float $quality_score,
        int $now
    ): \stdClass {
        global $DB;

        $v = new \stdClass();
        $v->questionid          = $question_id;
        $v->version_num         = $version_num;
        $v->documentid          = $document_id;
        $v->doc_version         = $doc_version;
        $v->question_text       = $qtext;
        $v->options_json        = $options_json;
        $v->correct_index       = $correct;
        $v->correct_answer_text = $correct_text;
        $v->explanation         = $explanation;
        $v->topic_label         = mb_substr($topic_label, 0, 255, 'UTF-8');
        $v->subtopic_label      = mb_substr($subtopic_label, 0, 255, 'UTF-8');
        $v->raw_topic_label     = mb_substr($raw_topic_label, 0, 255, 'UTF-8');
        $v->raw_subtopic_label  = mb_substr($raw_subtopic_label, 0, 255, 'UTF-8');
        $v->question_type       = $qtype;
        $v->difficulty          = $difficulty;
        $v->learning_objective  = $lo;
        $v->chunk_id            = $chunk_id;
        $v->source_pages_json   = $pages_json;
        $v->quality_score       = $quality_score;
        $v->timecreated         = $now;
        $v->id = $DB->insert_record('studyquestai_qversions', $v);
        return $v;
    }

    /**
     * Insert validation record linked to exact qversionid.
     */
    protected static function insert_validation_record(
        int $qversion_id,
        ?array $val,
        ?float $fallback_quality,
        int $now
    ): void {
        global $DB;

        if ($val === null) {
            $val = [];
        }

        $rec = new \stdClass();
        $rec->qversionid          = $qversion_id;
        $rec->decision            = mb_substr((string)($val['decision'] ?? 'accepted'), 0, 20, 'UTF-8');
        $rec->reasoning           = isset($val['reasoning']) ? (string)$val['reasoning'] : null;
        $rec->solved_index        = isset($val['solved_index']) && is_numeric($val['solved_index'])
            ? (int)$val['solved_index']
            : null;
        $rec->quality_score       = isset($val['quality_score']) && is_numeric($val['quality_score'])
            ? round((float)$val['quality_score'], 2)
            : $fallback_quality;
        $rec->repair_attempts     = (int)($val['repair_attempts'] ?? 0);
        $rec->issues_json         = json_encode(array_values($val['issues'] ?? []));
        $rec->repair_history_json = json_encode(array_values($val['repair_history'] ?? []));
        $rec->timecreated         = $now;
        $DB->insert_record('studyquestai_validation', $rec);
    }

    /**
     * Retrieve questions with multi-criteria filtering and role-based answer key stripping.
     *
     * @param array $filters
     * @param bool  $include_answer_keys
     * @return array
     */
    public static function retrieve_questions(array $filters, bool $include_answer_keys = false): array {
        global $DB;

        $course_id = (int)($filters['course_id'] ?? 0);
        if ($course_id <= 0) {
            throw new \InvalidArgumentException('course_id is required', 400);
        }

        $where = ['q.courseid = :courseid'];
        $params = ['courseid' => $course_id];

        // Status filter: default 'active', supports 'all' or comma-separated statuses.
        $status_raw = $filters['status'] ?? 'active';
        if (is_array($status_raw)) {
            $statuses = array_values(array_intersect(array_map('strval', $status_raw), self::VALID_STATUSES));
        } else if (is_string($status_raw) && strtolower(trim($status_raw)) !== 'all') {
            $parts = array_filter(array_map('trim', explode(',', strtolower($status_raw))));
            $statuses = array_values(array_intersect($parts, self::VALID_STATUSES));
        } else {
            $statuses = [];
        }

        if (!empty($statuses)) {
            list($st_sql, $st_params) = $DB->get_in_or_equal($statuses, SQL_PARAMS_NAMED, 'st');
            $where[] = "q.status $st_sql";
            $params += $st_params;
        }

        if (!empty($filters['document_id'])) {
            $where[] = "(q.documentid = :docid1 OR EXISTS (
                SELECT 1 FROM {studyquestai_doc_questions} dq
                 WHERE dq.questionid = q.id AND dq.documentid = :docid2
            ))";
            $params['docid1'] = (int)$filters['document_id'];
            $params['docid2'] = (int)$filters['document_id'];

            // Respect per-document association quarantine/retirement when filtering active questions for a specific document.
            if (!empty($statuses) && !in_array('quarantined', $statuses, true) && !in_array('retired', $statuses, true)) {
                $where[] = "NOT EXISTS (
                    SELECT 1 FROM {studyquestai_doc_questions} dqex
                     WHERE dqex.questionid = q.id
                       AND dqex.documentid = :docid_ex
                       AND dqex.assoc_status <> 'active'
                )";
                $params['docid_ex'] = (int)$filters['document_id'];
            }
        }

        if (!empty($filters['doc_version'])) {
            $where[] = "(d.doc_version = :docver1 OR EXISTS (
                SELECT 1 FROM {studyquestai_doc_questions} dq
                  JOIN {studyquestai_documents} d2 ON d2.id = dq.documentid
                 WHERE dq.questionid = q.id AND d2.doc_version = :docver2
            ))";
            $params['docver1'] = (int)$filters['doc_version'];
            $params['docver2'] = (int)$filters['doc_version'];
        }

        if (!empty($filters['topic_id'])) {
            $where[] = 'q.topicid = :topicid';
            $params['topicid'] = (int)$filters['topic_id'];
        }

        if (!empty($filters['subtopic_id'])) {
            $where[] = 'q.subtopicid = :subtopicid';
            $params['subtopicid'] = (int)$filters['subtopic_id'];
        }

        if (!empty($filters['question_type'])) {
            $where[] = 'qv.question_type = :qtype';
            $params['qtype'] = trim((string)$filters['question_type']);
        }

        if (!empty($filters['difficulty'])) {
            $where[] = 'qv.difficulty = :difficulty';
            $params['difficulty'] = trim((string)$filters['difficulty']);
        }

        if (isset($filters['min_quality_score']) && $filters['min_quality_score'] !== '' && $filters['min_quality_score'] !== null) {
            $where[] = 'COALESCE(qv.quality_score, q.quality_score, 0) >= :minquality';
            $params['minquality'] = (float)$filters['min_quality_score'];
        }

        if (isset($filters['selected_only']) && $filters['selected_only']) {
            $where[] = 'q.was_selected = 1';
        }

        if (!empty($filters['exclude_question_ids']) && is_array($filters['exclude_question_ids'])) {
            $excl = array_values(array_filter(array_map('intval', $filters['exclude_question_ids']), static function ($v) {
                return $v > 0;
            }));
            if (!empty($excl)) {
                list($ex_sql, $ex_params) = $DB->get_in_or_equal($excl, SQL_PARAMS_NAMED, 'ex', false);
                $where[] = "q.id $ex_sql";
                $params += $ex_params;
            }
        }

        $limit = isset($filters['limit']) ? (int)$filters['limit'] : (isset($filters['count']) ? (int)$filters['count'] : 0);
        if ($limit < 0) {
            $limit = 0;
        }

        $where_sql = implode(' AND ', $where);

        $sql = "SELECT q.id AS question_id,
                       q.courseid AS course_id,
                       q.documentid AS document_id,
                       q.topicid AS topic_id,
                       q.subtopicid AS subtopic_id,
                       q.content_fingerprint,
                       q.status,
                       q.was_selected,
                       q.timecreated AS question_created,
                       q.timemodified AS question_modified,
                       qv.id AS qversion_id,
                       qv.version_num,
                       qv.doc_version,
                       qv.question_text,
                       qv.options_json,
                       qv.correct_index,
                       qv.correct_answer_text,
                       qv.explanation,
                       qv.topic_label,
                       qv.subtopic_label,
                       qv.raw_topic_label,
                       qv.raw_subtopic_label,
                       qv.question_type,
                       qv.difficulty,
                       qv.learning_objective,
                       qv.chunk_id,
                       qv.source_pages_json,
                       COALESCE(qv.quality_score, q.quality_score) AS quality_score,
                       d.filename AS document_filename,
                       d.contenthash AS document_hash,
                       d.moodle_fileid AS document_moodle_file_id,
                       t.canonical_name AS canonical_topic_name,
                       st.canonical_name AS canonical_subtopic_name,
                       mq.moodle_questionid,
                       mq.moodle_qbankentryid,
                       mq.moodle_version,
                       mq.moodle_categoryid,
                       mq.moodle_answerids_json
                  FROM {studyquestai_questions} q
                  JOIN {studyquestai_qversions} qv ON qv.id = q.current_versionid
                  JOIN {studyquestai_documents} d ON d.id = q.documentid
             LEFT JOIN {studyquestai_topics} t ON t.id = q.topicid
             LEFT JOIN {studyquestai_topics} st ON st.id = q.subtopicid
             LEFT JOIN {studyquestai_moodle_qmap} mq ON mq.qversionid = qv.id
                 WHERE $where_sql
              ORDER BY COALESCE(qv.quality_score, q.quality_score, 0) DESC, q.id ASC";

        $rows = $DB->get_records_sql($sql, $params, 0, $limit);

        // Fetch latest validation record per qversionid in one query.
        $qversion_ids = [];
        foreach ($rows as $r) {
            $qversion_ids[] = (int)$r->qversion_id;
        }
        $validations_by_ver = [];
        if (!empty($qversion_ids)) {
            list($v_sql, $v_params) = $DB->get_in_or_equal($qversion_ids, SQL_PARAMS_NAMED, 'qv');
            $v_recs = $DB->get_records_select(
                'studyquestai_validation',
                "qversionid $v_sql",
                $v_params,
                'id DESC'
            );
            foreach ($v_recs as $vr) {
                if (!isset($validations_by_ver[$vr->qversionid])) {
                    $validations_by_ver[$vr->qversionid] = $vr;
                }
            }
        }

        $items = [];
        foreach ($rows as $r) {
            $options = json_decode((string)$r->options_json, true);
            if (!is_array($options)) {
                $options = [];
            }
            $pages = json_decode((string)$r->source_pages_json, true);
            if (!is_array($pages)) {
                $pages = [];
            }
            $answer_ids = json_decode((string)($r->moodle_answerids_json ?? 'null'), true);
            $val_rec = $validations_by_ver[$r->qversion_id] ?? null;

            $entry = [
                'question_id'          => (int)$r->question_id,
                'qversion_id'          => (int)$r->qversion_id,
                'version_num'          => (int)$r->version_num,
                'course_id'            => (int)$r->course_id,
                'document_id'          => (int)$r->document_id,
                'doc_version'          => (int)$r->doc_version,
                'document_filename'    => $r->document_filename,
                'document_hash'        => $r->document_hash,
                'document_moodle_file_id' => $r->document_moodle_file_id ? (int)$r->document_moodle_file_id : null,
                'topic_id'             => $r->topic_id ? (int)$r->topic_id : null,
                'subtopic_id'          => $r->subtopic_id ? (int)$r->subtopic_id : null,
                'topic'                => $r->canonical_topic_name ?: $r->topic_label,
                'subtopic'             => $r->canonical_subtopic_name ?: $r->subtopic_label,
                'raw_topic'            => $r->raw_topic_label,
                'raw_subtopic'         => $r->raw_subtopic_label,
                'content_fingerprint'  => $r->content_fingerprint,
                'status'               => $r->status,
                'was_selected'         => (bool)$r->was_selected,
                'question'             => $r->question_text,
                'options'              => $options,
                'question_type'        => $r->question_type,
                'difficulty'           => $r->difficulty,
                'learning_objective'   => $r->learning_objective,
                'chunk_id'             => is_numeric($r->chunk_id) ? (int)$r->chunk_id : $r->chunk_id,
                'pages'                => $pages,
                'quality_score'        => $r->quality_score !== null ? (float)$r->quality_score : null,
                'moodle_mapping'       => $r->moodle_questionid ? [
                    'moodle_questionid'    => (int)$r->moodle_questionid,
                    'moodle_qbankentryid'  => (int)$r->moodle_qbankentryid,
                    'moodle_version'       => (int)$r->moodle_version,
                    'moodle_categoryid'    => (int)$r->moodle_categoryid,
                    'moodle_answerids'     => is_array($answer_ids) ? $answer_ids : [],
                ] : null,
                'validation'           => $val_rec ? [
                    'decision'        => $val_rec->decision,
                    'quality_score'   => $val_rec->quality_score !== null ? (float)$val_rec->quality_score : null,
                    'repair_attempts' => (int)$val_rec->repair_attempts,
                    'issues'          => json_decode((string)$val_rec->issues_json, true) ?: [],
                    'repair_history'  => json_decode((string)$val_rec->repair_history_json, true) ?: [],
                ] : null,
                'timecreated'          => (int)$r->question_created,
                'timemodified'         => (int)$r->question_modified,
            ];

            if ($include_answer_keys) {
                $entry['correct']             = (int)$r->correct_index;
                $entry['correct_index']       = (int)$r->correct_index;
                $entry['correct_answer_text'] = $r->correct_answer_text;
                $entry['explanation']         = $r->explanation;
                if ($entry['validation'] !== null && $val_rec) {
                    $entry['validation']['reasoning']    = $val_rec->reasoning;
                    $entry['validation']['solved_index'] = $val_rec->solved_index !== null ? (int)$val_rec->solved_index : null;
                }
            }

            $items[] = $entry;
        }

        return [
            'status'               => 'ok',
            'course_id'            => $course_id,
            'count'                => count($items),
            'answer_keys_included' => $include_answer_keys,
            'questions'            => $items,
        ];
    }

    /**
     * Update a question's lifecycle status (`active`, `quarantined`, `retired`).
     */
    public static function update_question_status(int $course_id, int $question_id, string $new_status): array {
        global $DB;

        $new_status = strtolower(trim($new_status));
        if (!in_array($new_status, self::VALID_STATUSES, true)) {
            throw new \InvalidArgumentException(
                "Invalid status '$new_status'. Must be one of: " . implode(', ', self::VALID_STATUSES),
                400
            );
        }

        $q = $DB->get_record('studyquestai_questions', [
            'id'       => $question_id,
            'courseid' => $course_id,
        ]);
        if (!$q) {
            throw new \InvalidArgumentException("Question id=$question_id not found in course $course_id", 404);
        }

        $transaction = $DB->start_delegated_transaction();
        try {
            $q->status = $new_status;
            $q->timemodified = time();
            $DB->update_record('studyquestai_questions', $q);
            mastery_service::request_course($course_id, 'question_bank_change');
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            $transaction->rollback($e);
        }

        return [
            'status'      => 'ok',
            'question_id' => (int)$q->id,
            'course_id'   => (int)$q->courseid,
            'new_status'  => $q->status,
        ];
    }

    /**
     * Update per-document association status (`active`, `quarantined`, `retired`) without
     * invalidating a question globally for unrelated source documents.
     */
    public static function update_doc_association_status(
        int $course_id,
        int $document_id,
        int $question_id,
        string $new_status,
        ?string $reason = null
    ): array {
        global $DB;

        $new_status = strtolower(trim($new_status));
        if (!in_array($new_status, self::VALID_STATUSES, true)) {
            throw new \InvalidArgumentException(
                "Invalid association status '$new_status'. Must be one of: " . implode(', ', self::VALID_STATUSES),
                400
            );
        }

        $q = $DB->get_record('studyquestai_questions', [
            'id'       => $question_id,
            'courseid' => $course_id,
        ], '*', MUST_EXIST);
        $doc = $DB->get_record('studyquestai_documents', [
            'id'       => $document_id,
            'courseid' => $course_id,
        ], '*', MUST_EXIST);

        $rows = $DB->get_records('studyquestai_doc_questions', [
            'documentid' => (int)$doc->id,
            'questionid' => (int)$q->id,
        ]);

        $tx = $DB->start_delegated_transaction();
        try {
            if (empty($rows)) {
                $prov = new \stdClass();
                $prov->documentid        = (int)$doc->id;
                $prov->questionid        = (int)$q->id;
                $prov->qversionid        = (int)$q->current_versionid;
                $prov->was_selected      = (int)$q->was_selected;
                $prov->assoc_status      = $new_status;
                $prov->quarantine_reason = $reason;
                $prov->timecreated       = time();
                $DB->insert_record('studyquestai_doc_questions', $prov);
                $updated = 1;
            } else {
                $updated = 0;
                foreach ($rows as $row) {
                    $row->assoc_status = $new_status;
                    if ($reason !== null) {
                        $row->quarantine_reason = $reason;
                    }
                    $DB->update_record('studyquestai_doc_questions', $row);
                    $updated++;
                }
            }
            mastery_service::request_course($course_id, 'document_association_change');
            $tx->allow_commit();
        } catch (\Throwable $e) {
            $tx->rollback($e);
        }

        return [
            'status'      => 'ok',
            'course_id'   => $course_id,
            'document_id' => $document_id,
            'question_id' => $question_id,
            'new_status'  => $new_status,
            'rows_updated'=> $updated,
        ];
    }

    /**
     * List canonical topics and aliases for a course.
     */
    public static function get_course_topics(int $course_id): array {
        global $DB;

        $topics = $DB->get_records('studyquestai_topics', ['courseid' => $course_id], 'level ASC, parent_topicid ASC, id ASC');
        $aliases = $DB->get_records('studyquestai_topic_aliases', ['courseid' => $course_id], 'id ASC');
        $aliases_by_topic = [];
        foreach ($aliases as $a) {
            $aliases_by_topic[$a->topicid][] = [
                'raw_label'    => $a->raw_label,
                'match_method' => $a->match_method,
                'document_id'  => $a->documentid ? (int)$a->documentid : null,
            ];
        }

        $result = [];
        foreach ($topics as $t) {
            $result[] = [
                'topic_id'       => (int)$t->id,
                'course_id'      => (int)$t->courseid,
                'canonical_name' => $t->canonical_name,
                'canonical_key'  => $t->canonical_key,
                'parent_topicid' => (int)$t->parent_topicid,
                'level'          => $t->level,
                'aliases'        => $aliases_by_topic[$t->id] ?? [],
            ];
        }

        return [
            'status'    => 'ok',
            'course_id' => $course_id,
            'topics'    => $result,
        ];
    }

    /**
     * Retrieve source document metadata, versions, and optional Moodle stored PDF info.
     */
    public static function get_document(int $course_id, int $document_id, bool $include_content = false): array {
        global $DB;

        $doc = $DB->get_record('studyquestai_documents', [
            'id'       => $document_id,
            'courseid' => $course_id,
        ]);
        if (!$doc) {
            throw new \InvalidArgumentException("Document id=$document_id not found in course $course_id", 404);
        }

        $res = [
            'status'             => 'ok',
            'document_id'        => (int)$doc->id,
            'course_id'          => (int)$doc->courseid,
            'folder_id'          => (int)$doc->folderid,
            'filename'           => $doc->filename,
            'content_hash'       => $doc->contenthash,
            'filesize'           => (int)$doc->filesize,
            'doc_version'        => (int)$doc->doc_version,
            'parent_document_id' => $doc->parent_documentid ? (int)$doc->parent_documentid : null,
            'is_latest'          => (bool)$doc->is_latest,
            'moodle_file_id'     => $doc->moodle_fileid ? (int)$doc->moodle_fileid : null,
            'timecreated'        => (int)$doc->timecreated,
            'timemodified'       => (int)$doc->timemodified,
        ];

        $fs = get_file_storage();
        $coursecontext = \context_course::instance($course_id);
        $file = $doc->moodle_fileid
            ? $fs->get_file_by_id((int)$doc->moodle_fileid)
            : $fs->get_file($coursecontext->id, 'local_studyquestai', 'source_pdf', (int)$doc->id, '/', $doc->filename);

        if ($file) {
            $res['archived_in_moodle'] = true;
            $res['moodle_file_id'] = (int)$file->get_id();
            $res['pluginfile_url'] = \moodle_url::make_pluginfile_url(
                $coursecontext->id,
                'local_studyquestai',
                'source_pdf',
                (int)$doc->id,
                '/',
                $doc->filename
            )->out(false);
            if ($include_content) {
                $res['pdf_base64'] = base64_encode($file->get_content());
            }
        } else {
            $res['archived_in_moodle'] = false;
        }

        return $res;
    }
}
