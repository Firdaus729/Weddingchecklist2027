<?php
declare(strict_types=1);

/**
 * v1 seed lists (extracted verbatim from the v1 public/index.html) and the pure
 * v1 legacy-key helper. No I/O, no globals: everything here is unit-testable.
 *
 * Group mapping (legacy prefix -> section, kind, group label):
 *   pre-L  ringkasan  step      "Sebelum Nikah: Lelaki"            (STEPS)
 *   pre-P  ringkasan  step      "Sebelum Nikah: Perempuan"         (STEPS)
 *   dl     dokumen    checkbox  "Senarai Semak Dokumen: Lelaki"    (DOCL)
 *   dp     dokumen    checkbox  "Senarai Semak Dokumen: Perempuan" (DOCP)
 *   w      tempahan   vendor    "Perbelanjaan Wajib"               (WAJIB)
 *   v      tempahan   vendor    "Tempahan Majlis"                  (VEND)
 *   b0..b7 barangan   barang    one group per BARANG key, in object order,
 *                               label = the BARANG key (Malay v1 heading)
 * Group position = index within its section (ringkasan 0-1, dokumen 0-1,
 * tempahan 0-1, barangan 0-7). Item position = index in the v1 array.
 *
 * v1 labels that start with '*' are "Jika berkenaan": the '*' is stripped and
 * optional=true is set. Everything else is optional=false.
 *
 * The seed is passed (as JSON) to fn_migrate_v1(p_seed, ...). Its shape is a
 * list of {legacy, section, label, kind, position, items:[{label, optional}]}.
 */

function seed_docl(): array
{
    return ['Borang Pemohonan Berkahwin – Asal & 2 salinan', 'Kad Pengenalan Pemohon – 2 salinan', 'Kad Pengenalan Pasangan – 2 salinan', 'Sijil Lahir Pemohon – Asal & 2 salinan', 'Borang HIV Test KKM – Asal & 2 salinan', 'Borang Pemakluman Keputusan HIV PAID – Asal & 2 salinan', 'Sijil Kursus Kahwin – Asal & 2 salinan', '*Sijil Akuan Menganut Islam (jika daftar di luar negara) – Asal & 2 salinan', '*Kebenaran Majikan (jika Polis atau Tentera) – Asal & 2 salinan', '*Surat Pengesahan Mastautin (jika alamat IC bukan daerah/negeri tempat permohonan) – Asal & 2 salinan', '*Surat Kebenaran Mahkamah Syariah (jika pemohon bawah umur) – Asal & 2 salinan', '*Surat Perakuan nikah / ruju’ dan Sijil Kematian Suami Terdahulu Pasangan (jika status balu) – Asal & 2 salinan', 'Gambar (latar belakang ikut negeri / bersongkok) – 1 keping'];
}

function seed_docp(): array
{
    return ['Borang Pemohonan Berkahwin – Asal & 2 salinan', 'Kad Pengenalan Pemohon – 2 salinan', 'Kad Pengenalan Pasangan – 2 salinan', 'Sijil Lahir Pemohon – Asal & 2 salinan', 'Borang HIV Test KKM – Asal & 2 salinan', 'Borang Pemakluman Keputusan HIV PAID – Asal & 2 salinan', 'Sijil Kursus Kahwin – Asal & 2 salinan', 'Kad Pengenalan Wali – 2 salinan', 'Sijil Nikah / Cerai Ibu Bapa (yang ada tarikh nikah) – Asal & 2 salinan', '*Sijil Kematian Wali – Asal & 2 salinan', 'Borang Susunan Tertib Wali', 'Borang Pengesahan Tandatangan Wali', 'Surat Wakalah Wali', '*Sijil Akuan Menganut Islam (jika daftar di luar negara) – Asal & 2 salinan', '*Kebenaran Majikan (jika Polis atau Tentera) – Asal & 2 salinan', '*Surat Pengesahan Mastautin (jika alamat IC bukan daerah/negeri tempat permohonan) – Asal & 2 salinan', '*Surat Kebenaran Mahkamah Syariah (jika pemohon bawah umur) – Asal & 2 salinan', '*Surat kebenaran berkahwin dari pasangan (jika kahwin di kariah perempuan luar kariah negeri/negara) – Asal & 2 salinan', 'Gambar (latar belakang ikut negeri / bertudung) – 1 keping'];
}

function seed_steps(): array
{
    return ['Kursus Kahwin', 'Borang Nikah Online (SPPIM)', 'HIV Test', 'Cop Borang Imam Kariah', 'Hantar Borang', 'Senarai Semak dokumen'];
}

function seed_wajib(): array
{
    return ['Jurunikah', 'Mas Kahwin', 'Barangan Batal Air Sembahyang', 'Saksi (2 orang)'];
}

function seed_vend(): array
{
    return ['Dewan', 'MUA', 'Photographer', 'WCC / Videographer', 'Dulang Hantaran Husna', 'Dulang Hantaran Firdaus', 'Homestay Family Firdaus (JB)', 'Henna', 'DJ / PA system', 'Emcee', 'Bride Assistant', 'Groom Assistant', 'Kursus Kahwin', 'Catering', 'Baju Sanding', 'Baju Nikah', 'Pelamin', 'Welcome board & Cermin', 'Doorgift', 'Kad Kahwin', 'Kek Kahwin', 'Vendor Makanan'];
}

/** Order matters: the position of a key is its v1 group index g in "b{g}-{i}". */
function seed_barang(): array
{
    return [
        'Hantaran (Pengantin Perempuan)' => ['Gelang Emas (Mas Kahwin)', 'Handbag', 'Set Perfume', 'Body Care', 'Product Kesihatan / Supplement'],
        'Hantaran (Pengantin Lelaki)' => ['Cincin Kahwin', 'Perfume', 'Body Care / Skin Care', 'Jam Tangan', 'Kasut', 'Tumbler / Topi / Set tali pinggang', 'Towel / Pouch Bag'],
        'Akad Nikah (Perempuan)' => ['Socks', 'Tudung + Scarf + Pin', 'Bunga Tangan + Kipas', 'Crown', 'Veil', 'Baju', 'Kasut'],
        'Akad Nikah (Lelaki)' => ['Socks', 'Butang Baju', 'Baju', 'Songkok', 'Kasut', 'Sampin', 'Jam tangan'],
        'Bersanding (Perempuan)' => ['Socks', 'Crown & Aksesori', 'Kasut', 'Veil', 'Baju', 'Bunga Tangan + Kipas', 'Tudung + Scarf + Pin', 'Jam tangan'],
        'Bersanding (Lelaki)' => ['Socks', 'Butang Baju', 'Baju Sanding', 'Tengkolok + Aksesori', 'Kasut', 'Baju dalaman', 'Jam tangan'],
        'Bertandang (Perempuan)' => ['Socks', 'Crown & Aksesori', 'Kasut', 'Veil', 'Baju', 'Bunga Tangan + Kipas', 'Tudung + Scarf + Pin'],
        'Bertandang (Lelaki)' => ['Socks', 'Butang Baju', 'Baju Sanding', 'Tengkolok + Aksesori', 'Kasut', 'Baju dalaman', 'Jam tangan'],
    ];
}

/**
 * v1 label -> seed item. A leading '*' marks "Jika berkenaan": stripped, optional=true.
 * @return array{label:string, optional:bool}
 */
function seed_item(string $v1Label): array
{
    $optional = str_starts_with($v1Label, '*');
    return ['label' => $optional ? substr($v1Label, 1) : $v1Label, 'optional' => $optional];
}

/** @param list<string> $labels */
function seed_group(string $legacy, string $section, string $label, string $kind, int $position, array $labels): array
{
    return [
        'legacy' => $legacy,
        'section' => $section,
        'label' => $label,
        'kind' => $kind,
        'position' => $position,
        'items' => array_map('seed_item', $labels),
    ];
}

/** Full seed: list of group descriptors for fn_migrate_v1(p_seed). */
function seed_groups(): array
{
    $groups = [
        seed_group('pre-L', 'ringkasan', 'Sebelum Nikah: Lelaki', 'step', 0, seed_steps()),
        seed_group('pre-P', 'ringkasan', 'Sebelum Nikah: Perempuan', 'step', 1, seed_steps()),
        seed_group('dl', 'dokumen', 'Senarai Semak Dokumen: Lelaki', 'checkbox', 0, seed_docl()),
        seed_group('dp', 'dokumen', 'Senarai Semak Dokumen: Perempuan', 'checkbox', 1, seed_docp()),
        // Phase 2: Tempahan is split by majlis. WAJIB items belong to the nikah; the v1 vendor list
        // starts in "Belum diasingkan" and the user moves each item to its majlis.
        seed_group('w', 'tempahan', 'Majlis Nikah', 'vendor', 0, seed_wajib()),
        seed_group('x-sanding', 'tempahan', 'Majlis Persandingan', 'vendor', 1, []),
        seed_group('x-tandang', 'tempahan', 'Majlis Bertandang', 'vendor', 2, []),
        seed_group('v', 'tempahan', 'Belum diasingkan', 'vendor', 3, seed_vend()),
    ];
    $g = 0;
    foreach (seed_barang() as $title => $labels) {
        $groups[] = seed_group('b' . $g, 'barangan', $title, 'barang', $g, $labels);
        $g++;
    }
    return $groups;
}

/** JSON for the p_seed argument. */
function seed_json(): string
{
    return json_encode(seed_groups(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
}

/**
 * v1 legacy-key grammar (mirrors SQL fn_legacy_candidates and v1 index.html).
 * Returns the [legacy_key => items.data field] pairs for item $idx of a group.
 *   vendor : {prefix}{idx}-c / -a / -d      e.g. w0-c, v3-a, v3-d
 *   barang : {prefix}-{idx} (c), -dt (dt), -p (p)   e.g. b2-4, b2-4-dt, b2-4-p
 *   other  : {prefix}-{idx} (c)             e.g. pre-L-0, dl-5, dp-2
 * @return array<string,string>
 */
function legacy_key_candidates(string $kind, string $prefix, int $idx): array
{
    if ($kind === 'vendor') {
        $k = $prefix . $idx;
        return [$k . '-c' => 'c', $k . '-a' => 'a', $k . '-d' => 'd'];
    }
    $k = $prefix . '-' . $idx;
    if ($kind === 'barang') {
        return [$k => 'c', $k . '-dt' => 'dt', $k . '-p' => 'p'];
    }
    return [$k => 'c'];
}

/**
 * Inverse of legacy_key_candidates: parse a v1 key into its parts, or null when it
 * does not follow the grammar (such keys go to migration_unmapped). 'sd'/'st' are
 * settings, reported with kind 'setting'.
 * @return array{kind:string,prefix:string,idx:?int,field:string}|null
 */
function legacy_key_parse(string $key): ?array
{
    if ($key === 'sd' || $key === 'st') {
        return ['kind' => 'setting', 'prefix' => $key, 'idx' => null, 'field' => 'value'];
    }
    if (preg_match('/^(pre-[LP]|dl|dp)-(\d+)$/', $key, $m) === 1) {
        return ['kind' => 'checkbox', 'prefix' => $m[1], 'idx' => (int)$m[2], 'field' => 'c'];
    }
    if (preg_match('/^(w|v)(\d+)-([cad])$/', $key, $m) === 1) {
        return ['kind' => 'vendor', 'prefix' => $m[1], 'idx' => (int)$m[2], 'field' => $m[3]];
    }
    if (preg_match('/^(b\d+)-(\d+)(?:-(dt|p))?$/', $key, $m) === 1) {
        return ['kind' => 'barang', 'prefix' => $m[1], 'idx' => (int)$m[2], 'field' => $m[3] ?? 'c'];
    }
    return null;
}
