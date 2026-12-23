<?php
// จับคู่รหัสบริการ สปสช. กับ Lab / Lab Group / X-Ray ของ HOSxP แบบอัตโนมัติ (ผู้ใช้ขอ 23/12/2569)
// หาคู่จากชื่อรายการ เพราะรหัส lab ของแต่ละ รพ. ไม่เหมือนกัน · ระบบเสนอเท่านั้น เจ้าหน้าที่ตรวจแล้วกดบันทึกเอง
// บันทึกเฉพาะรหัสที่ยังไม่จับคู่และไม่ได้ตั้ง "ไม่เกี่ยวกับตู้" ไม่ทับของเดิม

class NhsoAutoMap
{
    private const MAX_NEAR = 8;

    /**
     * ชื่อที่ใช้หาแต่ละการตรวจ: names = ชื่อเต็มที่ตรงเป๊ะเมื่อตัดช่องว่าง/เครื่องหมาย (ติ๊กให้) · near = คำใกล้เคียง (เสนอให้เลือกเอง)
     * types = ชนิดที่ดูก่อนหลัง · all = เอาทุกรายการที่ชื่อตรง · urine = การตรวจปัสสาวะ (ปกติตัดชื่อที่เป็นปัสสาวะ/น้ำไขสันหลังออก)
     */
    private const TESTS = [
        'cbc' => ['types' => [3, 2], 'names' => ['CBC', 'COMPLETEBLOODCOUNT', 'CBCCOMPLETEBLOODCOUNT', 'COMPLETEBLOODCOUNTCBC'], 'near' => '/\bCBC\b|complete blood count/i'],
        'fbs' => ['types' => [2], 'names' => ['FBS', 'FPG', 'FASTINGBLOODSUGAR', 'FASTINGBLOODGLUCOSE', 'FASTINGPLASMAGLUCOSE', 'GLUCOSEFBS', 'GLUCOSEFPG', 'FBSGLUCOSE', 'BLOODSUGARFBS'], 'near' => '/\bFBS\b|\bFPG\b|fasting.*(sugar|glucose)/i'],
        'lipid' => ['types' => [3], 'names' => ['LIPIDPROFILE', 'LIPID'], 'near' => '/lipid/i'],
        'chol' => ['types' => [2], 'names' => ['CHOLESTEROL', 'TOTALCHOLESTEROL', 'CHOLESTEROLTOTAL'], 'near' => '/total chol|^chol/i'],
        'hdl' => ['types' => [2], 'names' => ['HDL', 'HDLC', 'HDLCHOLESTEROL', 'HDLCHOL'], 'near' => '/\bHDL\b/i'],
        'crea_egfr' => ['types' => [3], 'names' => ['CREATININEEGFR', 'CREATININEANDEGFR', 'CREGFR', 'CREATININE'], 'near' => '/creatinine|egfr/i'],
        'crea' => ['types' => [2], 'names' => ['CREATININE', 'SERUMCREATININE', 'CREATININESERUM', 'CREATININEBLOOD'], 'near' => '/creatinine/i'],
        'egfr' => ['types' => [2], 'names' => ['EGFR', 'GFR', 'EGFRCKDEPI', 'EGFRCKDEPIEQUATION'], 'near' => '/gfr/i'],
        'ast' => ['types' => [2], 'names' => ['SGOT', 'AST', 'SGOTAST', 'ASTSGOT'], 'near' => '/\bSGOT\b|\bAST\b/i'],
        'alt' => ['types' => [2], 'names' => ['SGPT', 'ALT', 'SGPTALT', 'ALTSGPT'], 'near' => '/\bSGPT\b|\bALT\b/i'],
        'hbsag' => ['types' => [2, 3], 'names' => ['HBSAG'], 'near' => '/HBs\s*-?Ag/i'],
        'antihcv' => ['types' => [2, 3], 'names' => ['ANTIHCV', 'HCVAB', 'HCVANTIBODY'], 'near' => '/anti\W*HCV|HCV\W*Ab/i'],
        'hcvcore' => ['types' => [2], 'names' => ['HCVCOREAG', 'HCVCOREANTIGEN'], 'near' => '/HCV core/i'],
        'hcvrna' => ['types' => [2], 'all' => true, 'names' => ['HCVRNA', 'HCVRNAPCR', 'HCVVIRALLOAD', 'HCVRNAVIRALLOAD', 'HCVRNAQUANTITATIVE', 'HCVRNAQUALITATIVE'], 'near' => '/HCV.*(RNA|viral|PCR)/i'],
        'fit' => ['types' => [2], 'urine' => true, 'names' => ['FIT', 'FITTEST', 'FECALIMMUNOCHEMICALTEST', 'FITTESTSTOOL'], 'near' => '/\bFIT\b|occult/i'],
        'hct' => ['types' => [2], 'names' => ['HCT', 'HEMATOCRIT', 'HCTHEMATOCRIT', 'HEMATOCRITHCT'], 'near' => '/\bHCT\b|hematocrit/i'],
        'vdrl' => ['types' => [2], 'names' => ['VDRL', 'RPR', 'VDRLRPR', 'RPRVDRL'], 'near' => '/\bVDRL\b|\bRPR\b/i'],
        'tpha' => ['types' => [2], 'names' => ['TPHA', 'TPPA', 'TPHATPPA'], 'near' => '/\bTPHA\b|\bTPPA\b|trepon/i'],
        'trep_rev' => ['types' => [2], 'names' => [], 'near' => '/trepon|syphilis|\bTPHA\b|\bTPPA\b/i'],
        'hiv' => ['types' => [2], 'names' => ['ANTIHIV', 'HIVAB', 'HIVAGAB', 'HIVANTIGENANTIBODY', 'ANTIHIVSCREENING'], 'near' => '/anti\W*HIV|HIV\W*A[bg]/i'],
        'hbtyping' => ['types' => [3, 2], 'names' => ['HBTYPING', 'HEMOGLOBINTYPING'], 'near' => '/(\bHb|hemoglobin)\W*typing/i'],
        'hbtyping_fetus' => ['types' => [3, 2], 'names' => [], 'near' => '/(\bHb|hemoglobin)\W*typing/i'],
        'dcip' => ['types' => [2], 'names' => ['DCIP', 'DCIPTEST', 'HBESCREENING', 'HBESCREEN', 'DCIPHBESCREENING'], 'near' => '/\bDCIP\b|\bHb\W*E\b/i'],
        'alpha' => ['types' => [2], 'names' => ['PCRFORALPHATHAL1', 'ALPHATHAL1PCR', 'ALPHATHALASSEMIA1PCR', 'PCRFORALPHATHALASSEMIA1', 'ALPHATHALASSEMIA1'], 'near' => '/alpha.*thal/i'],
        'beta' => ['types' => [2], 'names' => ['BETATHALASSEMIAPCR', 'PCRFORBETATHAL', 'PCRFORBETATHALASSEMIA', 'BETATHALASSEMIAMUTATION', 'BETATHALASSEMIAMUTATIONANALYSIS'], 'near' => '/beta.*thal/i'],
        'pnd' => ['types' => [2], 'names' => ['PNDTHALASSEMIA'], 'near' => '/\bPND\b|prenatal/i'],
        'upt' => ['types' => [2], 'urine' => true, 'names' => ['PREGNANCYTEST', 'URINEPREGNANCYTEST', 'UPT', 'PREGNANCYTESTURINE', 'UPTPREGNANCYTEST'], 'near' => '/pregnancy|\bUPT\b/i'],
        'chromo' => ['types' => [2], 'names' => ['CHROMOSOMESTUDY'], 'near' => '/chromosom/i'],
        'nipt' => ['types' => [2], 'names' => ['NIPT', 'NIPTTEST'], 'near' => '/\bNIPT\b/i'],
        'quad' => ['types' => [2, 3], 'names' => ['QUADRUPLETEST', 'QUADTEST', 'QUADMARKERS', 'QUADMARKERSAFPFREEBETAHCGUE3INHIBINA'], 'near' => '/\bquad/i'],
        'hpv' => ['types' => [2], 'names' => ['HPV', 'HPVDNA', 'HPVDNATEST', 'HPVTEST'], 'near' => '/\bHPV/i'],
        'pap' => ['types' => [2], 'names' => ['PAPSMEAR'], 'near' => '/\bPAP\b/i'],
        'lbc' => ['types' => [2], 'names' => ['LIQUIDBASEDCYTOLOGY', 'LIQUIDBASECYTOLOGY', 'LBC'], 'near' => '/liquid\W*base|thin\W*prep|\bLBC\b/i'],
        'brca' => ['types' => [2], 'names' => ['BRCA12', 'BRCA12DNAANALYSIS', 'BRCA1BRCA2'], 'near' => '/BRCA/i'],
        'xpert' => ['types' => [2, 3], 'names' => ['XPERTMTBRIF', 'GENEXPERTMTBRIF', 'GENEXPERTMTB', 'GENEXPERTTB'], 'near' => '/xpert/i'],
        'mdr' => ['types' => [2], 'names' => ['PCRFORMDRTB', 'PCRMDRTB', 'MTBMDRPCR', 'REALTIMEPCRMTBMDR'], 'near' => '/\bMDR\b/i'],
        'xdr' => ['types' => [2], 'names' => ['MTBXDR', 'XPERTMTBXDR', 'REALTIMEPCRMTBXDR'], 'near' => '/\bXDR\b/i'],
        'tblamp' => ['types' => [2], 'names' => ['TBLAMP'], 'near' => '/TB\W*LAMP/i'],
        'lpa' => ['types' => [2], 'names' => [], 'near' => '/line probe|\bLPA\b/i'],
        'afb' => ['types' => [2], 'fluid' => true, 'names' => ['AFB', 'AFBSTAIN', 'SPUTUMAFB', 'AFBSPUTUM'], 'near' => '/\bAFB\b/i'],
        'tbculture' => ['types' => [2], 'fluid' => true, 'names' => [], 'near' => '/culture.*(TB|mycobac)|(TB|mycobac\w*)\W.*culture/i'],
        'ovrdt' => ['types' => [2], 'urine' => true, 'names' => ['OVRDT', 'URINEOVRDT'], 'near' => '/\bOV\b|opisthorchis/i'],
        'tsh' => ['types' => [2], 'names' => [], 'near' => '/\bTSH\b/i'],
        'pku' => ['types' => [2], 'names' => [], 'near' => '/\bPKU\b|phenylketon/i'],
        'tms' => ['types' => [2], 'names' => [], 'near' => '/tandem mass|\bTMS\b/i'],
        'biopsy' => ['types' => [2], 'names' => [], 'near' => '/biopsy/i'],
        'cxr' => ['types' => [4], 'all' => true, 'names' => ['CHESTPA', 'CXR', 'CHESTXRAY', 'CXRPA', 'CHESTPACXR', 'CHESTPACHECKUP', 'CHESTPAUPRIGHT'], 'near' => '/\bchest\b|\bCXR\b/i'],
        'mammo' => ['types' => [4], 'all' => true, 'names' => ['MAMMOGRAPHYWITHUSOFBREAST', 'MAMMOGRAPHYWITHUS', 'MAMMOGRAPHYWITHUSCHECKUP', 'MAMMOGRAMWITHULTRASOUND', 'MAMMOGRAMULTRASOUND', 'MAMMOGRAMUS'], 'near' => '/mammo/i'],
        'ob_us' => ['types' => [4], 'names' => [], 'near' => '/(U\W?S\b|ultraso).*(\bOB|obstet|fetal|pregnan)|(\bOB\b|obstet|fetal).*(U\W?S\b|ultraso)/i'],
        'ekg' => ['types' => [4, 2], 'names' => ['EKG', 'ECG', 'EKG12LEAD', 'EKG12LEADS'], 'near' => '/\bEKG\b|\bECG\b/i'],
    ];

    /**
     * รหัสบริการ => ทางเลือก [[การตรวจที่ต้องมีครบ], ...] ใช้ทางเลือกแรกที่ชื่อตรงครบ · [] = ชุดบริการรวม ต้องจับคู่เอง
     * PP015 / PP213 / PP381 ตั้งใจไม่ใส่ CBC: เป็นรหัสฝากครรภ์/ธาลัสซีเมีย ถ้าใส่ ตู้จะถือว่ามีสิทธิ์ CBC ตรวจสุขภาพผิด ๆ
     */
    private const SERVICES = [
        'BK356' => [], 'BK4310' => [],
        'BK432' => [['fbs']], 'BK433' => [['cbc']], 'BK434' => [['lipid'], ['chol', 'hdl']], 'BK435' => [['crea_egfr'], ['crea', 'egfr']], 'BK436' => [['ast', 'alt']], 'BK438' => [['ekg']],
        'PP334' => [['cbc']], 'PP335' => [['lipid'], ['chol', 'hdl']], 'PP337' => [['cxr']], 'PP172' => [['cbc']], 'PP1722' => [['cbc']],
        'PP176' => [['hbsag']], 'PP177' => [['antihcv']], 'PP300' => [['hcvcore']], 'PP301' => [['hcvrna']], 'PP036' => [['fit']], 'PP029' => [['hct']], 'PP0291' => [['hct']],
        'PP006' => [['vdrl', 'hiv']], 'PP015' => [['vdrl', 'hiv', 'hbtyping']], 'PP170' => [['vdrl']], 'PP387' => [['vdrl']], 'PP171' => [['tpha']], 'PP390' => [['tpha']], 'PP384' => [['trep_rev']],
        'PP213' => [['dcip']], 'PP381' => [['dcip']], 'PP082' => [['hbtyping']], 'PP238' => [['hbtyping']], 'PP047' => [['hbtyping_fetus']],
        'PP083' => [['alpha']], 'PP085' => [['alpha']], 'PP086' => [['beta']], 'PP214' => [['beta']], 'PP169' => [['pnd']],
        'PP026' => [['upt']], 'PP027' => [['chromo']], 'PP053' => [['nipt']], 'PP373' => [['nipt']], 'PP151' => [['quad']], 'PP331' => [['quad']],
        'PP096' => [['hpv']], 'PP286' => [['hpv']], 'PP287' => [['hpv']], 'PP098' => [['pap']], 'PP095' => [['lbc']], 'PP060' => [['biopsy']], 'PP190' => [['brca']], 'PP191' => [['brca']],
        'PP289' => [['tblamp']], 'PP290' => [['xpert']], 'PP291' => [['mdr']], 'PP292' => [['lpa']], 'PP293' => [['lpa']], 'PP294' => [['xdr']], 'PP295' => [['afb']], 'PP296' => [['tbculture']], 'PP297' => [['tbculture']],
        'PP181' => [['ovrdt']], 'PP032' => [['tsh', 'pku']], 'PP219' => [['tsh', 'pku']], 'PP049' => [['tms']], 'PP117' => [['ob_us']], 'PP030' => [['ob_us']], 'PP302' => [['mammo']],
    ];

    /** ชื่อแบบเทียบเป๊ะ: ตัด "(LAB นอก)" ช่องว่าง และเครื่องหมาย */
    private static function key(string $name): string
    {
        return preg_replace('/[^\p{L}\p{M}\p{N}]+/u', '', mb_strtoupper(preg_replace('/\(\s*(LAB\s*นอก|ส่งนอก)\s*\)/iu', '', $name)));
    }

    /**
     * หาคู่ของรหัสที่ยังไม่จับคู่ · $services จาก NhsoServices::all() · $catalog จาก Hosxp::mapCatalog()
     * คืน sure = ชื่อตรงและมีครบ (หน้าจอติ๊กให้) · near = ต้องเลือกเอง · none = ไม่พบรายการใน HOSxP
     */
    public static function suggest(array $services, array $catalog): array
    {
        $items = $catalog['items'];
        foreach ($items as &$i) {
            $i['key'] = self::key($i['name']);
        }
        unset($i);
        $tests = [];
        $out = ['sure' => [], 'near' => [], 'none' => []];
        foreach ($services as $s) {
            if ($s['ignored'] || $s['items']) {
                continue;
            }
            $row = ['service_id' => $s['service_id'], 'service_name' => $s['service_name'], 'items' => []];
            $known = array_key_exists($s['service_id'], self::SERVICES);
            $sure = [];
            $near = [];
            foreach ($known ? self::SERVICES[$s['service_id']] : [] as $alt) {
                $picked = [];
                foreach ($alt as $t) {
                    $m = $tests[$t] = $tests[$t] ?? self::match(self::TESTS[$t], $items);
                    $picked[] = $m['sure'];
                    $near = array_merge($near, $m['sure'], $m['near']);
                }
                if (!$sure && $picked && !in_array([], $picked, true)) {
                    $sure = array_merge(...$picked);
                }
            }
            if (!$known) {
                $near = self::byWords($s['service_name'], $items); // รหัสใหม่ที่ไม่มีในรายการข้างบน
            }
            $list = [];
            foreach ($sure ?: $near as $i) {
                $list[$i['type'] . ':' . $i['code']] = ['type' => $i['type'], 'type_name' => NhsoServices::ITEM_TYPES[$i['type']], 'code' => $i['code'], 'name' => $i['name'], 'in_package' => $i['in_package']];
            }
            $row['items'] = array_values($list);
            $out[$sure ? 'sure' : ($list ? 'near' : 'none')][] = $row;
        }
        return $out;
    }

    /** sure = ชื่อตรงและไม่กำกวม (ชื่อซ้ำหลายรายการ = เอาตัวที่ใช้ใน Package ถ้ามีตัวเดียว) */
    private static function match(array $t, array $items): array
    {
        $exact = [];
        $near = [];
        foreach ($items as $i) {
            if (!in_array($i['type'], $t['types'], true)) {
                continue;
            }
            if (in_array($i['key'], $t['names'], true)) {
                $exact[$i['type']][] = $i;
            } elseif (preg_match($t['near'], $i['name']) && (!empty($t['fluid']) || !preg_match(empty($t['urine']) ? '/urine|ปัสสาวะ|\bCSF\b|fluid/iu' : '/\bCSF\b|fluid/iu', $i['name']))) {
                $near[] = $i;
            }
        }
        $sure = [];
        foreach ($t['types'] as $type) {
            $hit = $exact[$type] ?? [];
            if (!$sure && $hit) {
                $used = array_values(array_filter($hit, function ($i) { return $i['in_package']; }));
                $sure = !empty($t['all']) || count($hit) === 1 ? $hit : (count($used) === 1 ? $used : []);
                if (!$sure) { // กำกวม ให้เจ้าหน้าที่เลือก
                    return ['sure' => [], 'near' => self::best(array_merge($hit, $near))];
                }
            }
        }
        return ['sure' => $sure, 'near' => $sure ? [] : self::best($near)];
    }

    /** คำภาษาอังกฤษในชื่อบริการที่ตรงกับคำในชื่อรายการ (เสนอให้เลือกเอง) */
    private static function byWords(string $serviceName, array $items): array
    {
        preg_match_all('/[A-Za-z][A-Za-z0-9]{2,}/', $serviceName, $m);
        $words = array_diff(array_unique(array_map('strtoupper', $m[0])), ['TEST', 'THE', 'AND', 'FOR', 'WITH', 'LAB', 'DNA', 'RNA', 'PCR', 'BLOOD', 'SCREENING', 'METHOD', 'ANALYSIS']);
        $hit = [];
        foreach ($items as $i) {
            preg_match_all('/[A-Z0-9]{3,}/', strtoupper($i['name']), $w);
            if (array_intersect($words, $w[0])) {
                $hit[] = $i;
            }
        }
        return self::best($hit);
    }

    /** ตัวที่ใช้ใน Package ก่อน แล้วชื่อสั้นก่อน */
    private static function best(array $list): array
    {
        usort($list, function ($a, $b) {
            return [$b['in_package'], mb_strlen($a['name']), $a['code']] <=> [$a['in_package'], mb_strlen($b['name']), $b['code']];
        });
        return array_slice($list, 0, self::MAX_NEAR);
    }

    /** ใช้กับหน้าจอ: อ่าน HOSxP แล้วหาคู่ */
    public static function preview(): array
    {
        $services = NhsoServices::all();
        $todo = array_filter($services, function ($s) { return !$s['ignored'] && !$s['items']; });
        return $todo ? self::suggest($services, Hosxp::mapCatalog()) : ['sure' => [], 'near' => [], 'none' => []];
    }

    /** บันทึกคู่ที่เจ้าหน้าที่ติ๊ก $in = {maps: [{service_id, items: [{type, code, name}]}]} ผิดแถวเดียว = ไม่บันทึกเลย */
    public static function save(array $in, string $user): array
    {
        $maps = [];
        foreach (is_array($in['maps'] ?? null) ? $in['maps'] : [] as $m) {
            $id = is_array($m) && is_scalar($m['service_id'] ?? null) ? strtoupper(trim((string)$m['service_id'])) : '';
            $items = $id !== '' ? NhsoServices::cleanItems((array)($m['items'] ?? [])) : [];
            if (!$items) {
                throw new ApiError('VALIDATION', 'ไม่มีรายการที่จะจับคู่' . ($id !== '' ? ' (' . mb_substr($id, 0, 20) . ')' : ''), 422);
            }
            $maps[$id] = $items;
        }
        if (!$maps) {
            throw new ApiError('VALIDATION', 'ยังไม่ได้เลือกรายการ', 422);
        }
        $saved = [];
        $skipped = [];
        Db::tx(function (PDO $pdo) use ($maps, $user, &$saved, &$skipped) {
            foreach ($maps as $id => $items) {
                $id = (string)$id;
                $s = Db::one('SELECT ignored FROM checkup_nhso_service WHERE service_id = ? FOR UPDATE', [$id]);
                if (!$s) {
                    throw new ApiError('NOT_FOUND', 'ไม่พบรหัสบริการ ' . $id, 404);
                }
                if ((int)$s['ignored'] === 1 || Db::one('SELECT service_id FROM checkup_nhso_service_map WHERE service_id = ? LIMIT 1', [$id])) {
                    $skipped[] = $id; // มีคนจับคู่ไปแล้วระหว่างที่เปิดหน้าต่างนี้
                    continue;
                }
                NhsoServices::insertItems($pdo, $id, $items, $user);
                $saved[] = $id;
            }
        });
        return ['saved' => $saved, 'skipped' => $skipped];
    }
}
