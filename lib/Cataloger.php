<?php
namespace PDF2Biblio;

/**
 * PDF2Biblio — Kataloger cerdas v2.6.0 (gaya Perpustakaan Nasional RI).
 * 1) Edisi & cetakan: ordinal ID/EN, Romawi, "2nd revised ed.", printer's key, riwayat cetakan.
 * 2) DDC: KDT > OL > nama file > kategori Google Books > inferensi kata kunci (lokal, tanpa HTTP).
 * 3) Subjek: pecah kategori hierarkis, buang sampah OL, terjemah tajuk EN→ID, dedupe.
 * 4) Nomor panggil Perpusnas: [DDC] [3 HURUF entri utama] [huruf pertama judul] → "519.5 CHA b".
 *    Tanpa pengarang/korporasi → 3 huruf dari judul. Gelar & "dkk/et al" dibuang.
 */
class Cataloger
{
    private const ORD = [
        'pertama'=>1,'kedua'=>2,'ketiga'=>3,'keempat'=>4,'kelima'=>5,'keenam'=>6,'ketujuh'=>7,'kedelapan'=>8,'kesembilan'=>9,'kesepuluh'=>10,'kesebelas'=>11,'kedua belas'=>12,
        'first'=>1,'second'=>2,'third'=>3,'fourth'=>4,'fifth'=>5,'sixth'=>6,'seventh'=>7,'eighth'=>8,'ninth'=>9,'tenth'=>10,'eleventh'=>11,'twelfth'=>12,
    ];
    private const MONTHS = 'januari|februari|maret|april|mei|juni|juli|agustus|september|oktober|november|desember|january|february|march|april|may|june|july|august|september|october|november|december';
    private const ARTICLES = ['a','an','the','sebuah','suatu','si','sang','para'];
    private const CORP = '/^(?:Tim|Panitia|Lembaga|Badan|Kementerian|Departemen|Universitas|Institut|Politeknik|Sekolah|Fakultas|Jurusan|Program\s+Studi|Yayasan|Perpustakaan|Penerbit|PT\b|CV\b|Persero|Perum\b)/iu';

    /** Kata kunci (ID+EN) → DDC. Urutan spesifik; skor: judul=4, subjek=3, catatan=1 (+1 kata panjang). */
    private const DDC = [
        '004'     => 'komputer|computer|informatika|informatics|teknologi informasi|information technology|sistem informasi|information system',
        '005.1'   => 'pemrograman|programming|algoritma|algorithm|software engineering|rekayasa perangkat lunak|coding',
        '005.133' => 'bahasa pemrograman|programming language|python|javascript|php|java',
        '005.74'  => 'basis data|database|sql|mysql',
        '004.6'   => 'jaringan komputer|computer network|networking|tcp/ip',
        '004.678' => 'internet|world wide web',
        '005.8'   => 'keamanan siber|cybersecurity|keamanan data|data security|kriptografi|cryptography',
        '006.3'   => 'kecerdasan buatan|artificial intelligence|machine learning|pembelajaran mesin|deep learning|data mining',
        '010'     => 'bibliografi|bibliography',
        '020'     => 'perpustakaan|library science|ilmu perpustakaan|library and information',
        '030'     => 'ensiklopedia|encyclopedia',
        '070'     => 'jurnalisme|journalism|media massa|mass media|pers',
        '100'     => 'filsafat|philosophy',
        '150'     => 'psikologi|psychology',
        '158'     => 'pengembangan diri|self-help|motivasi diri',
        '160'     => 'logika|logic',
        '170'     => 'etika|ethics|moral',
        '200'     => 'agama|religion',
        '297'     => 'islam|islamic|al-quran|quran|hadis|hadith|fikih|fiqh|akhlak|tasawuf|syariah|sharia',
        '230'     => 'kristen|christian|christianity|protestan|katolik|catholic|teologi|theology',
        '294.5'   => 'hindu|hinduism',
        '294.3'   => 'buddha|buddhism',
        '300'     => 'ilmu sosial|social science|social sciences',
        '301'     => 'sosiologi|sociology',
        '302.2'   => 'komunikasi|communication',
        '303.4'   => 'perubahan sosial|social change',
        '305'     => 'kelompok sosial|social groups|studi gender|gender studies',
        '306'     => 'kebudayaan|culture|cultural|antropologi|anthropology',
        '306.85'  => 'keluarga|family',
        '307'     => 'masyarakat|community',
        '320'     => 'politik|politics|political science|ilmu politik|pemerintahan|government',
        '321'     => 'demokrasi|democracy|sistem pemerintahan',
        '324'     => 'pemilihan umum|election|pemilu|voting',
        '327'     => 'hubungan internasional|international relations|diplomasi|diplomacy',
        '330'     => 'ekonomi|economics',
        '332'     => 'keuangan|finance|perbankan|banking|bank',
        '332.4'   => 'uang|money|moneter|monetary|inflasi|inflation',
        '336.2'   => 'pajak|taxation|perpajakan|tax',
        '337'     => 'ekonomi internasional|international economics',
        '338'     => 'industri|industry|produksi|production',
        '338.9'   => 'pembangunan ekonomi|economic development|ekonomi pembangunan',
        '339'     => 'makroekonomi|macroeconomics',
        '340'     => 'hukum|law|legal|perundang-undangan|legislation',
        '341'     => 'hukum internasional|international law',
        '342'     => 'hukum tata negara|constitutional law|hukum administrasi negara',
        '345'     => 'hukum pidana|criminal law',
        '347'     => 'hukum perdata|civil law|hukum perjanjian',
        '351'     => 'administrasi negara|public administration|administrasi publik|kebijakan publik|public policy',
        '352'     => 'pemerintah daerah|local government|otonomi daerah',
        '355'     => 'militer|military|pertahanan|defense',
        '361'     => 'kesejahteraan sosial|social welfare|pekerjaan sosial|social work',
        '364'     => 'kriminologi|criminology|kejahatan|crime',
        '370'     => 'pendidikan|education',
        '371'     => 'guru|teacher|teaching|pengajaran|sekolah|school',
        '372'     => 'pendidikan dasar|elementary education|primary education|pendidikan anak usia dini|early childhood',
        '373'     => 'pendidikan menengah|secondary education',
        '375'     => 'kurikulum|curriculum',
        '378'     => 'pendidikan tinggi|higher education',
        '379'     => 'kebijakan pendidikan|education policy|educational policy',
        '380'     => 'perdagangan|commerce|ekspor|impor|export|import',
        '382'     => 'perdagangan internasional|international trade',
        '388'     => 'transportasi|transportation|transport',
        '390'     => 'adat istiadat|customs|folklor|folklore|mitologi|mythology',
        '400'     => 'bahasa|language|linguistik|linguistics',
        '413'     => 'kamus|dictionary|dictionaries',
        '415'     => 'tata bahasa|grammar',
        '420'     => 'bahasa inggris|english language|english grammar|toefl|ielts',
        '499.221' => 'bahasa indonesia|indonesian language',
        '492.7'   => 'bahasa arab|arabic language',
        '500'     => 'sains|science|ilmu pengetahuan alam|natural science',
        '510'     => 'matematika|mathematics|math',
        '512'     => 'aljabar|algebra',
        '515'     => 'kalkulus|calculus|mathematical analysis',
        '516'     => 'geometri|geometry|trigonometri|trigonometry',
        '519.2'   => 'probabilitas|probability|teori peluang|peluang',
        '519.5'   => 'statistik|statistics|statistika|biostatistik|biostatistics|statistical',
        '520'     => 'astronomi|astronomy|astrofisika|astrophysics',
        '530'     => 'fisika|physics',
        '540'     => 'kimia|chemistry',
        '550'     => 'ilmu bumi|earth science|geologi|geology',
        '570'     => 'biologi|biology|life science|ilmu hayati',
        '576.5'   => 'genetika|genetics|genetic|genom|genome|dna',
        '579'     => 'mikrobiologi|microbiology|mikroorganisme|microorganism',
        '580'     => 'botani|botany|tumbuhan|plant science|flora',
        '590'     => 'zoologi|zoology|hewan|fauna|animal',
        '600'     => 'teknologi|technology|ilmu terapan|applied science',
        '610'     => 'kedokteran|medicine|medical|kesehatan|health|klinis|clinical',
        '610.73'  => 'keperawatan|nursing|perawat',
        '611'     => 'anatomi|anatomy',
        '612'     => 'fisiologi|physiology',
        '613'     => 'gizi|nutrition|diet|kebugaran|fitness|kesehatan pribadi|personal health',
        '614'     => 'kesehatan masyarakat|public health',
        '614.4'   => 'epidemiologi|epidemiology|wabah|epidemic|pandemi|pandemic',
        '615'     => 'farmasi|pharmacy|farmakologi|pharmacology|obat|drug|pharmaceutical',
        '616'     => 'penyakit|disease|penyakit dalam|internal medicine|diagnosis',
        '616.8'   => 'neurologi|neurology|saraf|psikiatri|psychiatry|kesehatan mental|mental health',
        '616.994' => 'kanker|cancer|oncology|onkologi|tumor',
        '617'     => 'bedah|surgery|surgical|operasi',
        '618.1'   => 'ginekologi|gynecology',
        '618.2'   => 'kebidanan|midwifery|obstetri|obstetrics|kehamilan|pregnancy|persalinan|childbirth',
        '618.92'  => 'ilmu kesehatan anak|pediatrics|pediatric',
        '620'     => 'teknik|engineering|rekayasa',
        '621.3'   => 'teknik elektro|electrical engineering|elektronika|electronics|elektro',
        '621.8'   => 'teknik mesin|mechanical engineering|mesin|machine',
        '622'     => 'pertambangan|mining|mineral',
        '624'     => 'teknik sipil|civil engineering|struktur bangunan|structural',
        '628'     => 'teknik lingkungan|environmental engineering|sanitasi|sanitation|pengolahan limbah|waste',
        '629.1'   => 'penerbangan|aerospace|aeronautics|pesawat|aircraft',
        '629.2'   => 'otomotif|automotive|mobil|kendaraan|vehicle|car',
        '630'     => 'pertanian|agriculture|agribisnis|agribusiness',
        '633'     => 'tanaman pangan|field crops|padi|rice|jagung|corn|kedelai|soybean',
        '635'     => 'hortikultura|horticulture|berkebun|gardening|sayuran|vegetable',
        '636'     => 'peternakan|animal husbandry|ternak|livestock',
        '639'     => 'perikanan|fisheries|akuakultur|aquaculture|budidaya ikan|fish farming',
        '641.5'   => 'memasak|cooking|resep|recipe|tata boga|kuliner|culinary',
        '650'     => 'bisnis|business|manajemen bisnis|business administration',
        '657'     => 'akuntansi|accounting|akuntan|audit|auditing',
        '658'     => 'manajemen|management|manajemen strategis|strategic management',
        '658.15'  => 'manajemen keuangan|financial management|keuangan perusahaan|corporate finance',
        '658.3'   => 'sumber daya manusia|human resource|hrm|manajemen sdm|kepegawaian',
        '658.4092'=> 'kepemimpinan|leadership',
        '658.421' => 'kewirausahaan|entrepreneurship|umkm|small business|startup',
        '658.5'   => 'manajemen operasional|operations management',
        '658.8'   => 'pemasaran|marketing|penjualan|sales|selling',
        '660'     => 'teknik kimia|chemical engineering|kimia industri|industrial chemistry',
        '664'     => 'teknologi pangan|food technology|food science|pangan',
        '690'     => 'konstruksi bangunan|building construction|konstruksi|construction',
        '700'     => 'seni|art|kesenian|fine arts|seni rupa',
        '720'     => 'arsitektur|architecture',
        '740'     => 'desain|design|desain grafis|graphic design|menggambar|drawing',
        '741.5'   => 'komik|comic|manga|cartoon',
        '750'     => 'seni lukis|painting|lukisan',
        '770'     => 'fotografi|photography',
        '780'     => 'musik|music',
        '791.43'  => 'film|movie|cinema|perfilman|sinema',
        '792'     => 'teater|theater|theatre|seni peran|acting',
        '796'     => 'olahraga|sport|sports|sepak bola|football|soccer|atletik',
        '800'     => 'kesusastraan|literature|sastra',
        '808.02'  => 'menulis|writing|penulisan|authorship|creative writing',
        '808.81'  => 'puisi|poetry|poem',
        '808.82'  => 'drama|playwriting|naskah drama',
        '808.83'  => 'novel|fiksi|fiction|cerpen|cerita pendek|short story',
        '899.221' => 'sastra indonesia|indonesian literature',
        '900'     => 'sejarah|history',
        '910'     => 'geografi|geography|peta|atlas',
        '910.4'   => 'perjalanan|travel|wisata|tourism|pariwisata',
        '920'     => 'biografi|biography|autobiografi|autobiography|memoar|memoir',
        '959.8'   => 'sejarah indonesia|indonesian history',
    ];

    /** Kategori Google Books (BISAC) → DDC. */
    private const GB = [
        'Computers'=>'004','Mathematics'=>'510','Medical'=>'610','Science'=>'500','Physics'=>'530',
        'Chemistry'=>'540','Biology'=>'570','Life Sciences'=>'570','Nature'=>'500.5','Astronomy'=>'520',
        'Technology & Engineering'=>'600','Engineering'=>'620','Architecture'=>'720','Design'=>'740',
        'Business & Economics'=>'650','Accounting'=>'657','Management'=>'658','Marketing'=>'658.8',
        'Education'=>'370','Teaching'=>'371','Law'=>'340','Political Science'=>'320','History'=>'900',
        'Biography & Autobiography'=>'920','Social Science'=>'300','Sociology'=>'301','Anthropology'=>'306',
        'Psychology'=>'150','Self-Help'=>'158','Philosophy'=>'100','Religion'=>'200','Islam'=>'297',
        'Language Arts & Disciplines'=>'400','Foreign Language Study'=>'400','Linguistics'=>'410',
        'Literary Criticism'=>'800','Literary Collections'=>'800','Poetry'=>'808.81','Drama'=>'808.82',
        'Art'=>'700','Music'=>'780','Photography'=>'770','Performing Arts'=>'790','Motion pictures'=>'791.43',
        'Sports & Recreation'=>'796','Games'=>'794','Cooking'=>'641.5','Gardening'=>'635','Pets'=>'636',
        'Agriculture'=>'630','Health & Fitness'=>'613','Nursing'=>'610.73','Pharmacology'=>'615',
        'Family & Relationships'=>'306.85','True Crime'=>'364','Transportation'=>'388','Travel'=>'910',
        'House & Home'=>'640','Humor'=>'808.7','Comics & Graphic Novels'=>'741.5',
    ];

    /** Tajuk EN → tajuk Indonesia (padanan lazim). */
    private const TRANS = [
        'medicine'=>'Kedokteran','medical'=>'Kedokteran','health'=>'Kesehatan','public health'=>'Kesehatan masyarakat',
        'epidemiology'=>'Epidemiologi','biostatistics'=>'Biostatistik','statistics'=>'Statistik','statistical'=>'Statistik',
        'probability'=>'Teori peluang','mathematics'=>'Matematika','algebra'=>'Aljabar','geometry'=>'Geometri','calculus'=>'Kalkulus',
        'genetics'=>'Genetika','human genetics'=>'Genetika manusia','biology'=>'Biologi','microbiology'=>'Mikrobiologi',
        'botany'=>'Botani','zoology'=>'Zoologi','ecology'=>'Ekologi','anatomy'=>'Anatomi','physiology'=>'Fisiologi',
        'pharmacology'=>'Farmakologi','pharmacy'=>'Farmasi','nursing'=>'Keperawatan','midwifery'=>'Kebidanan',
        'obstetrics'=>'Obstetri','gynecology'=>'Ginekologi','pediatrics'=>'Ilmu kesehatan anak','nutrition'=>'Ilmu gizi',
        'diseases'=>'Penyakit','surgery'=>'Ilmu bedah','oncology'=>'Onkologi','cancer'=>'Kanker','neurology'=>'Neurologi',
        'psychiatry'=>'Psikiatri','mental health'=>'Kesehatan mental','psychology'=>'Psikologi','sociology'=>'Sosiologi',
        'anthropology'=>'Antropologi','economics'=>'Ekonomi','management'=>'Manajemen','business'=>'Bisnis',
        'accounting'=>'Akuntansi','finance'=>'Keuangan','banking'=>'Perbankan','marketing'=>'Pemasaran','taxation'=>'Perpajakan',
        'entrepreneurship'=>'Kewirausahaan','law'=>'Hukum','criminal law'=>'Hukum pidana','civil law'=>'Hukum perdata',
        'constitutional law'=>'Hukum tata negara','international law'=>'Hukum internasional','politics'=>'Politik',
        'political science'=>'Ilmu politik','democracy'=>'Demokrasi','elections'=>'Pemilihan umum',
        'international relations'=>'Hubungan internasional','public administration'=>'Administrasi publik',
        'education'=>'Pendidikan','teaching'=>'Pengajaran','curriculum'=>'Kurikulum','teachers'=>'Guru',
        'higher education'=>'Pendidikan tinggi','computer science'=>'Ilmu komputer','programming'=>'Pemrograman',
        'algorithms'=>'Algoritma','databases'=>'Basis data','computer networks'=>'Jaringan komputer',
        'artificial intelligence'=>'Kecerdasan buatan','machine learning'=>'Pembelajaran mesin',
        'software engineering'=>'Rekayasa perangkat lunak','information technology'=>'Teknologi informasi',
        'cybersecurity'=>'Keamanan siber','agriculture'=>'Pertanian','fisheries'=>'Perikanan','animal husbandry'=>'Peternakan',
        'cooking'=>'Tata boga','engineering'=>'Ilmu teknik','civil engineering'=>'Teknik sipil',
        'mechanical engineering'=>'Teknik mesin','electrical engineering'=>'Teknik elektro','chemical engineering'=>'Teknik kimia',
        'architecture'=>'Arsitektur','art'=>'Seni','painting'=>'Seni lukis','music'=>'Musik','photography'=>'Fotografi',
        'motion pictures'=>'Film','theater'=>'Teater','literature'=>'Kesusastraan','poetry'=>'Puisi','fiction'=>'Fiksi',
        'novels'=>'Novel','short stories'=>'Cerita pendek','drama'=>'Drama','history'=>'Sejarah','biography'=>'Biografi',
        'geography'=>'Geografi','philosophy'=>'Filsafat','ethics'=>'Etika','logic'=>'Logika','religion'=>'Agama',
        'islam'=>'Islam','qur\'an'=>'Al-Qur\'an','hadith'=>'Hadis','theology'=>'Teologi','christianity'=>'Kekristenan',
        'language'=>'Bahasa','linguistics'=>'Linguistik','grammar'=>'Tata bahasa','dictionaries'=>'Kamus',
        'english language'=>'Bahasa Inggris','indonesian language'=>'Bahasa Indonesia','arabic language'=>'Bahasa Arab',
        'communication'=>'Komunikasi','journalism'=>'Jurnalisme','mass media'=>'Media massa','culture'=>'Kebudayaan',
        'folklore'=>'Folklor','customs'=>'Adat istiadat','astronomy'=>'Astronomi','geology'=>'Geologi',
        'environmental science'=>'Ilmu lingkungan','physics'=>'Fisika','chemistry'=>'Kimia','sociology'=>'Sosiologi',
    ];

    private const JUNK = ['accessible book','protected daisy','in library','lending library','overdrive',
        'internet archive','open library','new york times bestseller','large type books','reading level-adult',
        'general','miscellaneous','uncategorized','books'];

    // ================= EDISI & CETAKAN =================
    public static function editionPrint(string $copy, string $all): array
    {
        $hay = $copy !== '' ? $copy : $all;
        $ord = implode('|', array_keys(self::ORD));
        $edN = 0; $rev = false; $cetN = 0; $cetWhen = ''; $hist = [];

        // Edisi berlabel: Edisi (ke-)N / Edition N / Ed. N / 2. Auflage / Édition / Edición
        if (preg_match('/\b(?:Edisi|Edition|Ed\.|Édition|Edición|Auflage)\s*(?:ke[-\s]*)?(\d{1,2}(?:st|nd|rd|th)?|[IVX]{1,5}|' . $ord . '|revisi(?:an)?|revised|baru|new|updated|enlarged|expanded)\b/iu', $hay, $m)) {
            $v = mb_strtolower($m[1]);
            if (preg_match('/^(revisi(?:an)?|revised|baru|new|updated|enlarged|expanded)$/', $v)) $rev = true;
            else $edN = self::ordinal($v);
        }
        // Ordinal di depan: "2nd edition" / "Second Edition" / "2. Auflage"
        if (!$edN && !$rev && preg_match('/\b(\d{1,2})(?:st|nd|rd|th|\.)\s*(?:edition|ed\.|Auflage)\b/iu', $hay, $m)) $edN = (int)$m[1];
        if (!$edN && !$rev && preg_match('/\b(' . $ord . ')\s+edition\b/iu', $hay, $m)) $edN = self::ordinal($m[1]);
        if (!$edN && !$rev && preg_match('/\b(?:revised\s+edition|rev\.\s*ed\.|edisi\s+(?:revisi(?:an)?|baru))\b/iu', $hay)) $rev = true;
        if ($edN && preg_match('/\b(?:revised|revisi)\b/iu', $hay)) $rev = true;

        // Cetakan (ID): "Cetakan ke-3", "Cetakan ketiga : Maret 2024" — kumpulkan riwayat.
        if (preg_match_all('/\bCetakan\s*(?:ke[-\s]*)?(\d{1,2}|[IVX]{1,5}|' . $ord . ')\b[ \t]*(?:[:,][ \t]*([^\r\n]{3,40}))?/iu', $hay, $mm, PREG_SET_ORDER)) {
            foreach (array_slice($mm, 0, 12) as $m) {
                $n = self::ordinal($m[1]);
                if ($n < 1 || $n > 50) continue;
                $when = trim((string)($m[2] ?? ''));
                if ($when !== '') {
                    $cut = preg_split('/\b(?:ISBN|Penerbit|Diterbitkan|Edisi|Hak|Copyright)\b/iu', $when);
                    $when = trim((string)($cut[0] ?? $when), " :;,.");
                    if (!preg_match('/(?:19|20)\d{2}|' . self::MONTHS . '/iu', $when)) $when = '';
                    $when = mb_substr($when, 0, 30);
                }
                $hist[$n] = $when;
                if ($n > $cetN) { $cetN = $n; $cetWhen = $when; }
            }
        }
        // Cetakan (EN): "3rd printing", "Printing number 5", "2nd impression"
        if (!$cetN && preg_match('/\b(\d{1,2})(?:st|nd|rd|th)?\s+(?:printing|impression)\b/iu', $hay, $m)) $cetN = (int)$m[1];
        if (!$cetN && preg_match('/\b(?:printing|impression)\s*(?:number)?\s*[:#]?\s*(\d{1,2})\b/iu', $hay, $m)) $cetN = (int)$m[1];
        // Printer's key "10 9 8 7 6 5 4 3 2 1" → cetakan = angka terkecil (wajib deret turun berselisih 1).
        if (!$cetN && preg_match('/(?<!\d)(\d{1,2}(?:[ \t]+\d{1,2}){4,9})(?!\d)/', $hay, $m)) {
            $seq = array_map('intval', (array)preg_split('/[ \t]+/', trim($m[1])));
            $ok = count($seq) >= 5;
            for ($i = 1; $i < count($seq); $i++) if ($seq[$i] !== $seq[$i - 1] - 1) { $ok = false; break; }
            $min = end($seq);
            if ($ok && $min >= 1 && $min <= 10) $cetN = $min;
        }

        $ed  = $edN ? ('Ed. ' . $edN . ($rev ? ' (revisi)' : '')) : ($rev ? 'Ed. Revisi' : '');
        $cet = $cetN ? ('Cet. ' . $cetN . ($cetWhen !== '' ? ' (' . $cetWhen . ')' : '')) : '';
        $history = '';
        if (count($hist) > 1) {
            ksort($hist); $p = [];
            foreach ($hist as $n => $w) $p[] = 'Cet. ' . $n . ($w !== '' ? ' (' . $w . ')' : '');
            $history = 'Riwayat cetakan: ' . implode('; ', $p);
        }
        return ['edition' => trim($ed . ($ed !== '' && $cet !== '' ? ', ' : '') . $cet), 'printing' => $cet, 'history' => $history];
    }

    private static function ordinal(string $s): int
    {
        $s = mb_strtolower(trim($s));
        if ($s === '') return 0;
        if (isset(self::ORD[$s])) return self::ORD[$s];
        if (preg_match('/^(\d{1,2})(?:st|nd|rd|th)?$/', $s, $m)) return (int)$m[1];
        if (preg_match('/^[ivx]{1,6}$/', $s)) {
            $r = ['i'=>1,'v'=>5,'x'=>10]; $n = 0; $prev = 0;
            for ($i = strlen($s) - 1; $i >= 0; $i--) { $v = $r[$s[$i]]; $n += $v < $prev ? -$v : $v; $prev = $v; }
            return $n;
        }
        return 0;
    }

    // ================= KLASIFIKASI =================
    public static function validClass(string $s): string
    {
        $c = (string)preg_replace('/[^0-9.]/', '', str_replace(',', '.', trim($s)));
        if (!preg_match('/^\d{1,3}(?:\.\d+)?$/', $c)) return '';
        $int = (int)explode('.', $c)[0];
        if ($int > 999) return '';
        $dot = strpos($c, '.');
        return str_pad((string)$int, 3, '0', STR_PAD_LEFT) . ($dot !== false ? rtrim(substr($c, $dot), '.') : '');
    }

    /** Inferensi DDC dari judul/subjek/catatan. Tie-break: kata yang muncul paling awal di judul. */
    public static function inferClass(string $title, array $subjects, string $extra): ?array
    {
        $t = mb_strtolower($title);
        $s = mb_strtolower(implode(' ; ', $subjects));
        $x = mb_strtolower(mb_substr($extra, 0, 4000));
        if ($t === '' && $s === '') return null;
        $best = null; $bestScore = 0.0; $bestPos = PHP_INT_MAX;
        foreach (self::DDC as $class => $kws) {
            $score = 0.0; $hit = ''; $pos = PHP_INT_MAX;
            foreach (explode('|', $kws) as $kw) {
                $re = '/(?<!\p{L})' . preg_quote($kw, '/') . '(?!\p{L})/u';
                $w = 0;
                if ($t !== '' && preg_match($re, $t, $m, PREG_OFFSET_CAPTURE)) { $w = 4; $pos = min($pos, (int)$m[0][1]); }
                elseif ($s !== '' && preg_match($re, $s)) $w = 3;
                elseif ($x !== '' && preg_match($re, $x)) $w = 1;
                if ($w > 0) { $score += $w + (mb_strlen($kw) >= 10 ? 1 : 0); if ($hit === '' || $w >= 4) $hit = $kw; }
            }
            if ($score <= 0) continue;
            $score = min($score, 12);
            if ($score > $bestScore || ($score === $bestScore && $pos < $bestPos)) {
                $bestScore = $score; $bestPos = $pos; $best = ['class' => $class, 'hit' => $hit];
            }
        }
        return ($best && $bestScore >= 4) ? $best : null;
    }

    public static function categoryClass(array $cats): string
    {
        foreach ($cats as $c) {
            $parts = array_map('trim', explode('/', (string)$c));
            for ($i = count($parts) - 1; $i >= 0; $i--) {
                foreach (self::GB as $k => $v) if (strcasecmp($parts[$i], $k) === 0) return $v;
            }
        }
        return '';
    }

    // ================= SUBJEK =================
    public static function tidySubjects(array $subs, int $max = 8): array
    {
        $out = []; $seen = [];
        foreach ($subs as $raw) {
            foreach (explode('/', (string)$raw) as $p) {
                $p = trim($p, " \t\n\r\0\x0B.,;:-–—()[]");
                if ($p === '' || mb_strlen($p) < 3 || mb_strlen($p) > 60) continue;
                if (preg_match('/\d{4}|^https?:|@/u', $p)) continue;
                $low = mb_strtolower($p);
                if (in_array($low, self::JUNK, true)) continue;
                $val = self::TRANS[$low] ?? $p;
                $key = mb_strtolower($val);
                if (isset($seen[$key])) continue;
                $seen[$key] = true;
                $out[] = $val;
                if (count($out) >= $max) return $out;
            }
        }
        return $out;
    }

    /** Padanan tajuk (untuk dedupe mst_topic di Importer). */
    public static function topicAlias(string $s): array
    {
        $low = mb_strtolower(trim($s)); $out = [];
        if (isset(self::TRANS[$low])) $out[] = self::TRANS[$low];
        foreach (self::TRANS as $en => $id) if (mb_strtolower($id) === $low) $out[] = ucwords($en);
        return $out;
    }

    // ================= NOMOR PANGGIL PERPUSNAS =================
    public static function callNumber(string $class, string $author, string $title): string
    {
        $class = self::validClass($class);
        if ($class === '') return '';
        $cut = self::cutter($author, $title);
        $tl  = self::titleLetter($title);
        return trim($class . ($cut !== '' ? ' ' . $cut : '') . ($tl !== '' ? ' ' . $tl : ''));
    }

    /** 3 huruf tajuk entri utama: nama balik/korporasi/nama tunggal/tanpa pengarang. */
    public static function cutter(string $author, string $title): string
    {
        $a = trim(explode(';', $author)[0] ?? '');
        $a = (string)preg_replace('/\((?:eds?\.?|editor|penyunting|compiler)\)/iu', '', $a);
        $a = trim((string)preg_replace('/\b(?:dkk\.?|et\s+al\.?)\s*$/iu', '', $a));
        $word = '';
        if ($a !== '') {
            if (preg_match(self::CORP, $a)) {
                $w = (array)preg_split('/\s+/u', (string)preg_replace('/^(?:PT\.?|CV\.?|Tim|The)\s+/iu', '', $a));
                foreach ($w as $x) { $x = (string)preg_replace('/[^\p{L}]/u', '', $x); if (mb_strlen($x) >= 3) { $word = $x; break; } }
            } else {
                $core = trim(explode(',', $a)[0]); // "Chan, Bertram" → Chan; "Abdul Kadir, S.Pd" → Abdul Kadir
                $core = (string)preg_replace('/^(?:Prof\.?|Dr\.?|Drs\.?|Dra\.?|Ir\.?|Hj?\.?|KH\.?|R\.A\.?)\s+/iu', '', $core);
                $words = array_values(array_filter((array)preg_split('/\s+/u', $core),
                    fn($x) => $x !== '' && (class_exists('\PDF2Biblio\Extractor') ? !Extractor::isDegree($x) : true)));
                if (!$words) $words = array_values(array_filter((array)preg_split('/\s+/u', $core)));
                $word = (string)end($words);
                $word = (string)preg_replace('/^(?:al|el|bin|binti|abu|abd)[-\s]/iu', '', $word);
            }
        }
        if ($word === '' && $title !== '') { // Perpusnas: tanpa pengarang → 3 huruf dari judul
            foreach ((array)preg_split('/\s+/u', $title) as $x) {
                if (!in_array(mb_strtolower($x), self::ARTICLES, true)) { $word = $x; break; }
            }
        }
        $word = (string)preg_replace('/[^\p{L}]/u', '', $word);
        return mb_strtoupper(mb_substr($word, 0, 3));
    }

    public static function titleLetter(string $title): string
    {
        $t = trim($title);
        if ($t === '') return '';
        $w = (array)preg_split('/\s+/u', $t);
        $pick = '';
        foreach ($w as $x) { if (!in_array(mb_strtolower($x), self::ARTICLES, true)) { $pick = $x; break; } }
        if ($pick === '') $pick = (string)($w[0] ?? '');
        $pick = (string)preg_replace('/^[^\p{L}\p{N}]+/u', '', $pick);
        return mb_strtolower(mb_substr($pick, 0, 1));
    }

    /** Dipanggil Enricher setelah perkayaan: rapikan subjek, isi DDC, bentuk nomor panggil. */
    public static function finalize(array &$d): array
    {
        $log = [];
        $d['subjects'] = self::tidySubjects((array)($d['subjects'] ?? []));
        $class = self::validClass((string)($d['classification'] ?? ''));
        if ($class === '') {
            $class = self::validClass(self::categoryClass((array)($d['_gbcats'] ?? [])));
            if ($class !== '') { $d['sources']['classification'] = 'GB'; $log[] = 'DDC ' . $class . ' dari kategori Google Books — verifikasi pustakawan.'; }
        }
        if ($class === '') {
            $inf = self::inferClass((string)($d['title'] ?? ''), (array)$d['subjects'], (string)($d['notes'] ?? ''));
            if ($inf) { $class = $inf['class']; $d['sources']['classification'] = 'INFER'; $log[] = 'DDC ' . $inf['class'] . ' disarankan (kata: "' . $inf['hit'] . '") — verifikasi pustakawan.'; }
        }
        $d['classification'] = $class;
        if (($d['sources']['call_number'] ?? '') !== 'FILE') {
            $cn = self::callNumber($class, (string)($d['author'] ?? ''), (string)($d['title'] ?? ''));
            if ($cn !== '') { $d['call_number'] = $cn; $d['sources']['call_number'] = 'PNRI'; $log[] = 'Nomor panggil (gaya Perpusnas): ' . $cn; }
        }
        if ($d['subjects']) $log[] = 'Subjek dirapikan: ' . count($d['subjects']) . ' tajuk (EN→ID bila ada padanan).';
        return $log;
    }
}