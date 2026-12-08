<?php
namespace PDF2Biblio;

/**
 * PDF2Biblio — penyimpanan relasional penuh ke SLiMS (v2.5.0).
 * INSERT dinamis (kompatibel skema lama/baru).
 * Perubahan penting:
 *  - biblio.labels TIDAK ditulis: kolom itu berisi array terserialisasi (unserialize di core).
 *  - ISBN divalidasi (checksum) sebelum masuk biblio & dipakai deteksi duplikat.
 *  - syncIndex() mengembalikan status; gagal indeks dilaporkan, tidak diam-diam.
 *  - webroot() memperbaiki str_replace('' , ...) yang selama ini no-op.
 *  - slug() null-safe (preg bisa null pada UTF-8 rusak; trim(null) deprecated di PHP 8.2).
 */
class Importer
{
    private static array $cols = [];
    private static string $err = ''; // pesan error query terakhir (mysqli PHP 8.1+ melempar exception meski @)

    private static function cols($dbs, string $t): array
    {
        if (!isset(self::$cols[$t])) {
            self::$cols[$t] = [];
            try { $r = @$dbs->query("SHOW COLUMNS FROM `$t`"); } catch (\Throwable $e) { $r = false; }
            if ($r) while ($row = $r->fetch_assoc()) self::$cols[$t][] = $row['Field'];
        }
        return self::$cols[$t];
    }

    private static function e($dbs, $v): string
    {
        return method_exists($dbs, 'real_escape_string') ? $dbs->real_escape_string((string)$v) : $dbs->escape_string((string)$v);
    }

    private static function one($dbs, string $sql): ?array
    {
        try { $r = @$dbs->query($sql); } catch (\Throwable $e) { return null; }
        return ($r && $r->num_rows) ? $r->fetch_assoc() : null;
    }

    private static function ins($dbs, string $t, array $data): int
    {
        $c = self::cols($dbs, $t);
        if (!$c) return 0;
        $data = array_intersect_key($data, array_flip($c));
        $cols = []; $vals = [];
        foreach ($data as $k => $v) {
            if ($v === null || $v === '') continue;
            $cols[] = "`$k`"; $vals[] = "'" . self::e($dbs, $v) . "'";
        }
        if (!$cols) return 0;
        try {
            $ok = @$dbs->query("INSERT INTO `$t` (" . implode(',', $cols) . ") VALUES (" . implode(',', $vals) . ")");
        } catch (\Throwable $e) {
            self::$err = $e->getMessage();
            return 0;
        }
        if (!$ok) { self::$err = (string)$dbs->error; return 0; }
        return (int)$dbs->insert_id;
    }

    private static function master($dbs, string $t, string $idc, string $nc, string $name, array $extra = []): int
    {
        $name = trim($name);
        if ($name === '' || !self::cols($dbs, $t)) return 0;
        $row = self::one($dbs, "SELECT `$idc` FROM `$t` WHERE `$nc`='" . self::e($dbs, $name) . "' LIMIT 1");
        if ($row) return (int)$row[$idc];
        $now = date('Y-m-d H:i:s');
        return self::ins($dbs, $t, array_merge([$nc => $name, 'input_date' => $now, 'last_update' => $now], $extra));
    }

    private static function lookup($dbs, string $t, string $idc, string $base, array $names): int
    {
        $c = self::cols($dbs, $t);
        if (!$c) return 0;
        $nc = null;
        foreach ([$base . '_name', $base, 'name'] as $cand) if (in_array($cand, $c)) { $nc = $cand; break; }
        if (!$nc) return 0;
        // PK tabel RDA SLiMS = 'id'; '<base>_id' hanya nama FK di biblio. Resolve dari kolom nyata.
        $ic = null;
        foreach ([$idc, 'id', $base . '_id'] as $cand) if (in_array($cand, $c)) { $ic = $cand; break; }
        if (!$ic) return 0;
        // Exact dulu (hindari 'text' tertangkap 'tactile text'), baru LIKE fallback.
        foreach ($names as $n) {
            $row = self::one($dbs, "SELECT `$ic` FROM `$t` WHERE `$nc`='" . self::e($dbs, $n) . "' LIMIT 1");
            if ($row) return (int)$row[$ic];
        }
        foreach ($names as $n) {
            $row = self::one($dbs, "SELECT `$ic` FROM `$t` WHERE `$nc` LIKE '%" . self::e($dbs, $n) . "%' LIMIT 1");
            if ($row) return (int)$row[$ic];
        }
        return 0;
    }

    private static function langId($dbs, string $code): string
    {
        $code = strtolower(trim($code)) ?: 'id';
        $code = ['ind'=>'id','eng'=>'en'][$code] ?? substr($code, 0, 5);
        $row = self::one($dbs, "SELECT language_id FROM mst_language WHERE language_id='" . self::e($dbs, $code) . "' LIMIT 1");
        if ($row) return $row['language_id'];
        $row = self::one($dbs, "SELECT language_id FROM mst_language WHERE language_name LIKE '%indonesia%' LIMIT 1");
        return $row ? $row['language_id'] : 'en';
    }

    private static function slug(string $t): string
    {
        $s = (string)preg_replace('/[^\p{L}\p{N}]+/u', '-', mb_strtolower($t));
        return mb_substr(trim($s, '-'), 0, 60) ?: 'buku';
    }

    /** ISBN bersih & valid checksum; string kosong bila tidak valid. */
    private static function normIsbn(string $raw): string
    {
        $n = strtoupper((string)preg_replace('/[^0-9Xx]/', '', $raw));
        if (class_exists('\PDF2Biblio\Extractor')) {
            if (strlen($n) === 13 && Extractor::isbn13($n)) return $n;
            if (strlen($n) === 10 && Extractor::isbn10($n)) return Extractor::to13($n);
            return '';
        }
        return (strlen($n) === 13 || strlen($n) === 10) ? $n : '';
    }

    /** Webroot stabil (SWB SLiMS berubah tergantung script yang berjalan). */
    public static function webroot(): string
    {
        $script = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
        $root = preg_replace('#/(admin|plugins)/.*$#', '/', $script);
        if (!is_string($root) || $root === '') $root = '/';
        return rtrim($root, '/') . '/';
    }

    // ================= B2/B3 helpers =================
    private static function nameOf($dbs, string $t, string $ic, string $nc, $id): string
    {
        if (!$id || !self::cols($dbs, $t)) return '';
        $row = self::one($dbs, "SELECT `$nc` FROM `$t` WHERE `$ic`='" . self::e($dbs, $id) . "' LIMIT 1");
        return $row ? (string)$row[$nc] : '';
    }

    private static function firstId($dbs, string $t, string $ic): int
    {
        if (!self::cols($dbs, $t)) return 0;
        $row = self::one($dbs, "SELECT `$ic` FROM `$t` ORDER BY `$ic` ASC LIMIT 1");
        return $row ? (int)$row[$ic] : 0;
    }

    private static function memberTypeIds($dbs): array
    {
        if (!self::cols($dbs, 'mst_member_type')) return [];
        $ids = [];
        try {
            $r = @$dbs->query("SELECT member_type_id FROM mst_member_type ORDER BY member_type_id ASC");
            if ($r) while ($x = $r->fetch_assoc()) $ids[] = (int)$x['member_type_id'];
        } catch (\Throwable $e) {}
        return $ids;
    }

    /** B3: nilai status dibaca dari definisi kolom item (enum/char), bukan asumsi. */
    private static function itemStatus($dbs): string
    {
        try {
            $r = @$dbs->query("SHOW COLUMNS FROM `item`");
            if ($r) while ($x = $r->fetch_assoc()) {
                if (($x['Field'] ?? '') !== 'status') continue;
                if (preg_match_all("/'([^']+)'/", (string)($x['Type'] ?? ''), $m) && $m[1]) {
                    return in_array('t', $m[1], true) ? 't' : $m[1][0];
                }
            }
        } catch (\Throwable $e) {}
        return 't';
    }

    /** B3: satu eksemplar otomatis; kode unik, tipe koleksi & lokasi dari opts/default. */
    private static function makeItem($dbs, int $bid, array $r, array $o, int $uid, string $now): array
    {
        if (!self::cols($dbs, 'item')) return [];
        $collId = (int)($o['coll_type'] ?? 0) ?: self::firstId($dbs, 'mst_collection_type', 'coll_type_id');
        $locId  = (int)($o['location'] ?? 0) ?: self::firstId($dbs, 'mst_location', 'location_id');
        $prefix = substr((string)preg_replace('/[^A-Za-z0-9]/', '', (string)($o['item_prefix'] ?? 'P2B')), 0, 6);
        $code = ''; $copyNo = 1;
        for ($n = 1; $n <= 50; $n++) {
            $cand = $prefix . str_pad((string)$bid, 7, '0', STR_PAD_LEFT) . '-' . $n;
            if (!self::one($dbs, "SELECT item_id FROM item WHERE item_code='" . self::e($dbs, $cand) . "' LIMIT 1")) { $code = $cand; $copyNo = $n; break; }
        }
        if ($code === '') return [];
        $iid = self::ins($dbs, 'item', [
            'biblio_id' => $bid, 'item_code' => $code,
            'call_number' => ($r['call_number'] ?? '') !== '' ? $r['call_number'] : ($r['classification'] ?? ''),
            'coll_type_id' => $collId ?: null, 'location_id' => $locId ?: null,
            'status' => self::itemStatus($dbs), 'copy_no' => $copyNo,
            'input_date' => $now, 'last_update' => $now, 'uid' => $uid,
        ]);
        if (!$iid) return [];
        return [
            'code' => $code,
            'coll' => self::nameOf($dbs, 'mst_collection_type', 'coll_type_id', 'coll_type_name', $collId),
            'loc'  => self::nameOf($dbs, 'mst_location', 'location_id', 'location_name', $locId),
        ];
    }

    /** B2: upsert baris search_biblio agar judul impor langsung terindeks pencarian OPAC. */
    private static function syncIndex($dbs, int $bid, array $r, array $authorNames, array $topicNames, array $ids, string $label, array $item, string $cname, string $now): bool
    {
        if (!self::cols($dbs, 'search_biblio')) return false;
        try { @$dbs->query("DELETE FROM search_biblio WHERE biblio_id=$bid"); } catch (\Throwable $e) {}
        $id = self::ins($dbs, 'search_biblio', [
            'biblio_id' => $bid,
            'title' => $r['title'] ?? '', 'edition' => $r['edition'] ?? '', 'isbn_issn' => $r['isbn'] ?? '',
            'author' => implode('; ', $authorNames), 'topic' => implode('; ', $topicNames),
            'gmd' => self::nameOf($dbs, 'mst_gmd', 'gmd_id', 'gmd_name', $ids['gmd']),
            'publisher' => $r['publisher'] ?? '', 'publish_place' => $r['place'] ?? '',
            'language' => self::nameOf($dbs, 'mst_language', 'language_id', 'language_name', $ids['lang']),
            'classification' => $r['classification'] ?? '', 'spec_detail_info' => $r['notes'] ?? '',
            'carrier_type' => self::nameOf($dbs, 'mst_carrier_type', 'id', 'carrier_type', $ids['carrier']),
            'content_type' => self::nameOf($dbs, 'mst_content_type', 'id', 'content_type', $ids['content']),
            'media_type' => self::nameOf($dbs, 'mst_media_type', 'id', 'media_type', $ids['media']),
            'location' => $item['loc'] ?? '', 'publish_year' => $r['year'] ?? '',
            'notes' => $r['notes'] ?? '', 'series_title' => $r['series'] ?? '',
            'items' => $item['code'] ?? '', 'collection_types' => $item['coll'] ?? '',
            'call_number' => $r['call_number'] ?? '', 'opac_hide' => 0, 'promoted' => 0,
            'labels' => '', 'collation' => $r['collation'] ?? '', 'image' => $cname,
            'input_date' => $now, 'last_update' => $now,
        ]);
        if (!$id) self::$err = 'search_biblio: ' . (self::$err !== '' ? self::$err : (string)$dbs->error);
        return $id > 0;
    }

    public static function save(array $r, array $o, $dbs, int $uid): array
    {
        $now = date('Y-m-d H:i:s');
        $title = trim((string)($r['title'] ?? ''));
        if ($title === '') return ['ok'=>false, 'msg'=>'Judul kosong.'];

        $isbnRaw = strtoupper((string)preg_replace('/[^0-9Xx]/', '', (string)($r['isbn'] ?? '')));
        $isbn = self::normIsbn($isbnRaw);
        $isbnNote = ($isbnRaw !== '' && $isbn === '') ? ' — ISBN "' . $isbnRaw . '" tidak valid, dikosongkan' : '';

        if (!empty($o['skip_dup'])) {
            $dup = null;
            if ($isbn !== '') $dup = self::one($dbs, "SELECT biblio_id FROM biblio WHERE isbn_issn='" . self::e($dbs, $isbn) . "' LIMIT 1");
            if (!$dup && ($r['year'] ?? '') !== '')
                $dup = self::one($dbs, "SELECT biblio_id FROM biblio WHERE LOWER(title)='" . self::e($dbs, mb_strtolower($title)) . "' AND publish_year='" . self::e($dbs, $r['year']) . "' LIMIT 1");
            if ($dup) return ['ok'=>true, 'dup'=>true, 'id'=>(int)$dup['biblio_id'], 'msg'=>'Duplikat — dilewati (#' . $dup['biblio_id'] . ').' . $isbnNote];
        }

        $pubId = self::master($dbs, 'mst_publisher', 'publisher_id', 'publisher_name', (string)($r['publisher'] ?? ''));
        $placeId = self::master($dbs, 'mst_place', 'place_id', 'place_name', (string)($r['place'] ?? ''));
        $attach = !empty($o['attach']) && !empty($r['_pdf']) && is_file($r['_pdf']);

        // B3: lampiran privat hanya bila ada tipe anggota untuk access_limit.
        $priv = !empty($o['private']);
        $limitIds = [];
        if ($priv) {
            $limitIds = array_values(array_filter(array_map('intval', (array)($o['limit'] ?? []))));
            if (!$limitIds) $limitIds = self::memberTypeIds($dbs);
            if (!$limitIds) $priv = false;
        }

        $gmdId = self::lookup($dbs, 'mst_gmd', 'gmd_id', 'gmd', ['teks', 'text']) ?: null;
        $ctId  = self::lookup($dbs, 'mst_content_type', 'content_type_id', 'content_type', ['text', 'teks']) ?: null;
        $mtId  = self::lookup($dbs, 'mst_media_type', 'media_type_id', 'media_type', $attach ? ['computer', 'komputer'] : ['unmediated']) ?: null;
        $crId  = self::lookup($dbs, 'mst_carrier_type', 'carrier_type_id', 'carrier_type', $attach ? ['online resource', 'sumber daya online'] : ['volume']) ?: null;
        $langId = self::langId($dbs, (string)($r['language'] ?? 'id'));
        $label = (string)($o['label'] ?? '');

        $data = [
            'title' => $title, 'edition' => $r['edition'] ?? '', 'isbn_issn' => $isbn,
            'publisher_id' => $pubId ?: null, 'publish_place_id' => $placeId ?: null,
            'publish_year' => $r['year'] ?? '',
            'collation' => ($r['collation'] ?? '') !== '' ? $r['collation'] : (($r['pages'] ?? '') !== '' ? $r['pages'] . ' hlm.' : ''),
            'series_title' => $r['series'] ?? '', 'call_number' => $r['call_number'] ?? '',
            'classification' => $r['classification'] ?? '', 'language_id' => $langId,
            'gmd_id' => $gmdId, 'content_type_id' => $ctId, 'media_type_id' => $mtId, 'carrier_type_id' => $crId,
            'notes' => trim((string)($r['notes'] ?? '')), 'spec_detail_info' => trim((string)($r['notes'] ?? '')),
            // labels TIDAK diisi: kolom biblio.labels = array terserialisasi (unserialize di core).
            // Jejak batch sudah ada di plugin_pdf2biblio_log.
            'opac_hide' => 0, 'promoted' => 0, 'uid' => $uid, 'input_date' => $now, 'last_update' => $now,
        ];
        if (in_array('notes', self::cols($dbs, 'biblio'))) unset($data['spec_detail_info']);
        else unset($data['notes']);

        self::$err = '';
        $bid = self::ins($dbs, 'biblio', $data);
        if (!$bid) return ['ok'=>false, 'msg'=>'Gagal insert biblio: ' . (self::$err !== '' ? self::$err : (string)$dbs->error)];

        $authorNames = [];
        $level = 1;
        foreach (array_slice(array_filter(array_map('trim', explode(';', (string)($r['author'] ?? '')))), 0, 12) as $n) {
            $org = preg_match('/^(Tim|Panitia|Lembaga|Badan|Kementerian|Universitas|Institut|Fakultas|Jurusan|Program Studi|Penerbit|PT\b|CV\b)/iu', $n);
            $aid = self::master($dbs, 'mst_author', 'author_id', 'author_name', $n, ['authority_type' => $org ? 'o' : 'p', 'author_year' => '', 'auth_list' => '']);
            if ($aid) { self::ins($dbs, 'biblio_author', ['biblio_id'=>$bid, 'author_id'=>$aid, 'level'=>$level, 'input_date'=>$now, 'last_update'=>$now]); $authorNames[] = $n; }
            $level = 2;
        }

        $topicNames = [];
        $subs = is_array($r['subjects'] ?? null) ? $r['subjects'] : explode(',', (string)($r['subjects'] ?? ''));
        foreach (array_slice(array_filter(array_map('trim', $subs)), 0, 8) as $s) {
            $s = mb_substr((string)$s, 0, 60);
            $tid = 0;
            // BARU: pakai tajuk yang sudah ada (EN/ID dianggap sama) — cegah duplikat topik.
            if (class_exists('\PDF2Biblio\Cataloger')) {
                foreach (array_merge([$s], Cataloger::topicAlias($s)) as $cand) {
                    $row = self::one($dbs, "SELECT topic_id FROM mst_topic WHERE LOWER(topic)='" . self::e($dbs, mb_strtolower($cand)) . "' LIMIT 1");
                    if ($row) { $tid = (int)$row['topic_id']; break; }
                }
            }
            if (!$tid) $tid = self::master($dbs, 'mst_topic', 'topic_id', 'topic', $s, ['topic_type' => 't']);
            if ($tid) { self::ins($dbs, 'biblio_topic', ['biblio_id'=>$bid, 'topic_id'=>$tid, 'level'=>1, 'input_date'=>$now, 'last_update'=>$now]); $topicNames[] = $s; }
        }

        // B3: eksemplar otomatis (opsional).
        $item = !empty($o['item']) ? self::makeItem($dbs, $bid, $r, $o, $uid, $now) : [];

        if ($attach) {
            $dir = rtrim(SB, '/') . '/repository';
            if (!is_dir($dir)) @mkdir($dir, 0775, true);
            if (is_dir($dir) && is_writable($dir)) {
                $slug = self::slug($title); $tk = substr((string)($r['token'] ?? 'x'), 0, 6);
                $name = $slug . '_' . $tk . '.pdf'; $i = 1;
                while (file_exists($dir . '/' . $name)) $name = $slug . '_' . $tk . '_' . $i++ . '.pdf';
                if (@copy($r['_pdf'], $dir . '/' . $name)) {
                    $fid = self::ins($dbs, 'files', ['file_title'=>$title, 'file_name'=>$name, 'file_url'=>'repository/' . $name,
                        'file_dir'=>'repository', 'mime_type'=>'application/pdf', 'file_desc'=>'PDF buku — impor PDF2Biblio',
                        'uploader_id'=>$uid, 'input_date'=>$now, 'last_update'=>$now]);
                    if ($fid) self::ins($dbs, 'biblio_attachment', [
                        'biblio_id'=>$bid, 'file_id'=>$fid,
                        'access_type' => $priv ? 'private' : 'public',
                        'access_limit' => $priv ? serialize($limitIds) : '',
                    ]);
                }
            }
        }

        $cname = '';
        if (!empty($r['_cover']) && is_file($r['_cover'])) {
            $blob = (string)@file_get_contents($r['_cover']);
            $info = @getimagesizefromstring($blob);
            if ($info) {
                $ext = ['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp','image/gif'=>'gif'][$info['mime']] ?? 'jpg';
                $cdir = rtrim(SB, '/') . '/images/docs';
                if (!is_dir($cdir)) @mkdir($cdir, 0775, true);
                $cname = 'p2b_' . $bid . '_' . substr((string)($r['token'] ?? 'x'), 0, 6) . '.' . $ext;
                if (is_writable($cdir) && @file_put_contents($cdir . '/' . $cname, $blob)) {
                    if (in_array('image', self::cols($dbs, 'biblio'))) {
                        try { @$dbs->query("UPDATE biblio SET image='" . self::e($dbs, $cname) . "' WHERE biblio_id=$bid"); } catch (\Throwable $e) {}
                    } else {
                        $fid = self::ins($dbs, 'files', ['file_title'=>'Cover ' . $title, 'file_name'=>$cname, 'file_url'=>'images/docs/' . $cname,
                            'file_dir'=>'images/docs', 'mime_type'=>$info['mime'], 'uploader_id'=>$uid, 'input_date'=>$now, 'last_update'=>$now]);
                        if ($fid) self::ins($dbs, 'biblio_attachment', ['biblio_id'=>$bid, 'file_id'=>$fid, 'access_type'=>'public', 'access_limit'=>'']);
                    }
                } else {
                    $cname = '';
                }
            }
        }

        // B2: sinkron indeks OPAC (gagal indeks tidak boleh membatalkan simpan, tapi harus dilaporkan).
        $indexed = false;
        try {
            $indexed = self::syncIndex($dbs, $bid, $r, $authorNames, $topicNames,
                ['gmd'=>$gmdId, 'lang'=>$langId, 'content'=>$ctId, 'media'=>$mtId, 'carrier'=>$crId],
                $label, $item, $cname, $now);
        } catch (\Throwable $e) { self::$err = 'index: ' . $e->getMessage(); }

        return ['ok'=>true, 'dup'=>false, 'id'=>$bid,
            'msg' => 'Tersimpan #' . $bid . ($item ? ' + eksemplar ' . $item['code'] : '')
                . ($indexed ? '' : ' — indeks OPAC gagal, jalankan System > Biblio Indexes') . $isbnNote,
            'item_code' => $item['code'] ?? '',
            'opac' => self::webroot() . 'index.php?p=show_detail&id=' . $bid];
    }
}