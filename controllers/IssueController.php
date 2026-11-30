<?php
class IssueController extends Controller {

    private $issueModel;

    public function __construct($db) {
        parent::__construct($db);
        $this->issueModel = new IssueModel($db);
    }

    // ต้องตรงกับ buildIssueWhereClause() (helpers/functions.php)
    private function canViewIssue($user, $issue) {
        if ($issue['submitted_by'] == $user['id']) {
            return true;
        }
        if (isHQ($user)) {
            return !empty($issue['handled_by_central'])
                && in_array($issue['status'], issueCentralVisibleStatuses());
        }
        return $issue['office_name'] === $user['office_name'];
    }

    // ตัวแปรที่ view รายการ/partial ใช้ (ใช้ extract() ที่ผู้เรียก) เดิมเขียนซ้ำใน index() และ ajax_list()
    private function listData($user, $filters) {
        return $this->buildListData($this->issueModel, 'issues', $user, $filters);
    }

    public function index() {
        $user    = Auth::currentUser();
        $filters = $this->standardListFilters();

        extract($this->listData($user, $filters));

        $pageTitle = 'แจ้งปัญหาการใช้งานโปรแกรม';
        $this->render('issues/index', get_defined_vars());
    }

    public function create() {
        Auth::requireLogin();
        $pageTitle = 'แจ้งปัญหาการใช้งานโปรแกรม';
        $this->render('issues/create', get_defined_vars());
    }

    public function store() {
        Auth::requireLogin();
        Auth::checkCsrf();

        $back = APP_URL . '/?page=issues&action=create';
        $titleRaw  = (isset($_POST['title']) && is_string($_POST['title']))  ? trim($_POST['title'])  : '';
        $detailRaw = (isset($_POST['detail']) && is_string($_POST['detail'])) ? trim($_POST['detail']) : '';
        if ($titleRaw === '' || $detailRaw === '') {
            redirectWithFlash($back, 'error', 'กรุณากรอกชื่อเรื่องและรายละเอียดปัญหา');
        }
        if (strlen($titleRaw) > 255) {
            redirectWithFlash($back, 'error', 'ชื่อเรื่องยาวเกินไป (ไม่เกิน 255 ตัวอักษร)');
        }
        $issueTypeRaw = (isset($_POST['issue_type']) && is_string($_POST['issue_type']))   ? $_POST['issue_type']   : '';
        $programRaw   = (isset($_POST['program_name']) && is_string($_POST['program_name'])) ? $_POST['program_name'] : '';
        // ต้องเป็นค่าที่ระบบมีให้เลือกเท่านั้น
        $typeOptions = getIssueTypeOptions();
        $progOptions = getProgramOptions();
        if (!is_string($issueTypeRaw) || !isset($typeOptions[$issueTypeRaw]) ||
            !is_string($programRaw)   || !isset($progOptions[$programRaw])) {
            redirectWithFlash($back, 'error', 'กรุณาเลือกประเภทปัญหาและโปรแกรม');
        }

        $user      = Auth::currentUser();
        $typeName  = $this->db->escape((isset($_POST['cooperative_type_name']) && is_string($_POST['cooperative_type_name'])) ? $_POST['cooperative_type_name'] : '');
        $coopId    = isset($_POST['cooperative_id']) ? intval($_POST['cooperative_id']) : 0;
        $issueType = $this->db->escape($issueTypeRaw);
        $program   = $this->db->escape($programRaw);
        $title     = $this->db->escape($titleRaw);
        $detail    = $this->db->escape($detailRaw);

        $coop = $this->db->fetchOne(
            "SELECT * FROM cooperatives WHERE id=$coopId AND type_name='$typeName'"
        );
        if (!$coop) {
            redirectWithFlash($back, 'error', 'ข้อมูลสหกรณ์ไม่ถูกต้อง');
        }
        // ต้องเป็นสหกรณ์ในสำนักงานของผู้แจ้ง (ส่วนกลางแจ้งแทนได้ทุกแห่ง)
        if (!(isHQ($user) || $coop['office_name'] === $user['office_name'])) {
            redirectWithFlash($back, 'error', 'คุณไม่มีสิทธิ์แจ้งปัญหาของสหกรณ์นี้');
        }

        $prefix     = Ticket::prefix('ISS');
        $ticketCode = Ticket::next($this->db, 'issues', $prefix);

        // ไฟล์แนบ (ไม่บังคับ)
        $attachmentPath = '';
        $attachmentName = '';
        if (isset($_FILES['attachment'])) {
            $result = FileUpload::uploadAttachment($_FILES['attachment'], 'issues', $ticketCode);
            if (!$result['success']) {
                redirectWithFlash($back, 'error', 'ไฟล์แนบ: ' . $result['error']);
            }
            $attachmentPath = $result['filename'];
            $attachmentName = $result['original_name'];
        }

        $coopCode          = $this->db->escape($coop['code']);
        $coopName          = $this->db->escape($coop['name']);
        $officeName        = $this->db->escape($coop['office_name']);
        $submittedBy       = intval($user['id']);
        $attachmentEsc     = $this->db->escape($attachmentPath);
        $attachmentNameEsc = $this->db->escape($attachmentName);

        // เลขที่ชน UNIQUE KEY -> ขอเลขใหม่แล้วลองอีก สูงสุด 5 ครั้ง
        $ok = false;
        for ($try = 0; $try < 5 && !$ok; $try++) {
            if ($try > 0) {
                $ticketCode = Ticket::next($this->db, 'issues', $prefix);
            }
            $ticketEsc = $this->db->escape($ticketCode);
            $ok = $this->db->query(
                "INSERT INTO issues
                 (ticket_code, cooperative_type_name, cooperative_id, cooperative_code, cooperative_name,
                  office_name, issue_type, program_name, title, detail, attachment, attachment_name,
                  submitted_by, status)
                 VALUES
                 ('$ticketEsc', '$typeName', $coopId, '$coopCode', '$coopName',
                  '$officeName', '$issueType', '$program', '$title', '$detail', '$attachmentEsc', '$attachmentNameEsc',
                  $submittedBy, 'pending')"
            );
        }
        if (!$ok) {
            if ($attachmentPath !== '') FileUpload::deleteFile($attachmentPath);
            redirectWithFlash($back, 'error', 'บันทึกเรื่องแจ้งปัญหาไม่สำเร็จ กรุณาลองใหม่อีกครั้ง');
        }

        $issueId = $this->db->insertId();
        $this->issueModel->addLog($issueId, 'แจ้งปัญหา', $submittedBy);

        // เรื่องที่ยังไม่ส่งส่วนกลาง เจ้าหน้าที่ส่วนกลางมองไม่เห็น จึงไม่ส่งแจ้งเตือนให้ (กันลิงก์ที่เปิดไม่ได้)
        $staffIds = ($coop['office_name'] === HQ_OFFICE) ? array() : array_unique(array_merge(
            Notification::getUsersByRoleOfficeOnly($this->db, 'admin', $coop['office_name']),
            Notification::getUsersByRoleOfficeOnly($this->db, 'inspector', $coop['office_name'])
        ));
        $staffIds = array_values(array_diff($staffIds, array($submittedBy)));
        Notification::createForMultipleIssue($this->db, $staffIds, $issueId, 'issue_status',
            'มีเรื่องแจ้งปัญหาใหม่',
            'เรื่อง ' . $ticketCode . ' จาก ' . $coop['name'] . ' รอตรวจสอบ');

        redirectWithFlash(APP_URL . '/?page=issues', 'success', 'แจ้งปัญหาสำเร็จ รหัส: ' . $ticketCode);
    }

    public function detail() {
        $id    = isset($_GET['id']) ? intval($_GET['id']) : 0;
        $issue = $this->issueModel->getById($id);
        if (!$issue) {
            redirectWithFlash(APP_URL . '/?page=issues', 'error', 'ไม่พบรายการแจ้งปัญหา');
        }
        if (!$this->canViewIssue(Auth::currentUser(), $issue)) {
            redirectWithFlash(APP_URL . '/?page=issues', 'error', 'คุณไม่มีสิทธิ์ดูรายการนี้');
        }

        $logs = $this->issueModel->getLogs($issue['id']);

        $pageTitle = 'รายละเอียดปัญหา ' . $issue['ticket_code'];
        $this->render('issues/detail', get_defined_vars());
    }

    // ผู้แจ้งเรื่องเป็นผู้เลือกเอง: ดำเนินการเอง (รอตรวจสอบ -> กำลังดำเนินการ)
    public function start() {
        $this->changeStatus('pending', 'in_progress', 'รับเรื่องดำเนินการเอง', 'local');
    }

    // ผู้แจ้งเรื่องเป็นผู้เลือกเอง: ส่งต่อให้ส่วนกลาง (รอตรวจสอบ -> ส่งส่วนกลาง)
    public function escalate() {
        $this->changeStatus('pending', 'sent_central', 'ส่งต่อให้ส่วนกลาง', 'local');
    }

    // ส่วนกลางรับเรื่องมาดำเนินการ (ส่งส่วนกลาง -> กำลังดำเนินการ)
    public function accept_central() {
        $this->changeStatus('sent_central', 'in_progress', 'ส่วนกลางรับเรื่องดำเนินการ', 'hq_admin');
    }

    // ดำเนินการเสร็จสิ้น (กำลังดำเนินการ -> สำเร็จ) สิทธิ์ดูใน changeStatus โหมด 'context'
    public function complete() {
        $this->changeStatus('in_progress', 'completed', 'ดำเนินการสำเร็จ', 'context');
    }

    // ส่งกลับไปแก้ไข: ผู้แจ้งดึงกลับเอง (รอตรวจสอบ/กำลังดำเนินการที่จังหวัด) หรือ admin ส่วนกลางส่งกลับเรื่องที่อยู่กับส่วนกลาง
    // กฎอยู่ที่ returnForEditRules()['issues']
    public function revision() {
        $ctx = $this->authorizeReturnForEdit('issues', 'issues', 'issue_id');
        $this->commitReturnForEdit('issues', 'issues', $ctx);

        $issue  = $ctx['row'];
        $userId = intval($ctx['user']['id']);
        $this->issueModel->addLog(intval($issue['id']), 'ส่งกลับแก้ไข', $userId, $ctx['note']);
        if ($ctx['actor'] !== 'submitter' && intval($issue['submitted_by']) !== $userId) {
            Notification::createForIssue($this->db, intval($issue['submitted_by']), intval($issue['id']), 'issue_status',
                'เรื่องแจ้งปัญหาถูกส่งกลับแก้ไข',
                'เรื่อง ' . $issue['ticket_code'] . ' ถูกส่งกลับ กรุณาแก้ไขและส่งใหม่');
        }
        $this->returnDone('issues');
    }

    public function edit() {
        $this->renderResubmitForm('issues', 'issues', 'issue_id', 'แจ้งปัญหาการใช้งาน');
    }

    // แก้ไขและส่งใหม่: เริ่มสเต็ปใหม่ที่ "รอตรวจสอบ" (ล้าง handled_by_central ใน resubmitSimple)
    public function resubmit() {
        $issue  = $this->resubmitSimple('issues', 'issues', 'issue_id', 'issues', $this->issueModel);
        $issueId = intval($issue['id']);

        // เรื่องที่ส่งใหม่กลับเป็น pending (ล้างสถานะส่วนกลาง) ส่วนกลางมองไม่เห็น จึงไม่ส่งแจ้งเตือนให้
        $staffIds = ($issue['office_name'] === HQ_OFFICE) ? array() : array_unique(array_merge(
            Notification::getUsersByRoleOfficeOnly($this->db, 'admin', $issue['office_name']),
            Notification::getUsersByRoleOfficeOnly($this->db, 'inspector', $issue['office_name'])
        ));
        $staffIds = array_values(array_diff($staffIds, array(intval($issue['submitted_by']))));
        Notification::createForMultipleIssue($this->db, $staffIds, $issueId, 'issue_status',
            'เรื่องแจ้งปัญหาถูกส่งใหม่หลังแก้ไข',
            'เรื่อง ' . $issue['ticket_code'] . ' แก้ไขและส่งใหม่ รอตรวจสอบ');

        redirectWithFlash(APP_URL . '/?page=issues&action=detail&id=' . $issueId, 'success', 'ส่งเรื่องใหม่สำเร็จ');
    }

    private function changeStatus($fromStatus, $toStatus, $actionLabel, $mode) {
        Auth::requireLogin();
        Auth::checkCsrf(); // ตรวจก่อนอ่าน DB/ตรวจสิทธิ์
        $id    = isset($_POST['issue_id']) ? intval($_POST['issue_id']) : 0;
        $issue = $this->db->fetchOne("SELECT * FROM issues WHERE id=$id AND status='$fromStatus'");
        if (!$issue) {
            redirectWithFlash(APP_URL . '/?page=issues', 'error', 'ไม่พบรายการหรือสถานะไม่ถูกต้อง');
        }

        $user = Auth::currentUser();
        switch ($mode) {
            case 'hq_admin':
                $allowed = userHasRole($user, 'admin') && isHQ($user);
                break;
            case 'context':
                // เรื่องที่เคยส่งส่วนกลาง: เฉพาะ admin ส่วนกลางบันทึกผลได้ / เรื่องที่จังหวัดทำเอง: ส่วนกลางบันทึกแทนไม่ได้
                if (!empty($issue['handled_by_central'])) {
                    $allowed = userHasRole($user, 'admin') && isHQ($user);
                } else {
                    $allowed = canHandleIssue($user, $issue);
                }
                break;
            default: // 'local'
                $allowed = canHandleIssue($user, $issue);
                break;
        }
        if (!$allowed) {
            redirectWithFlash(APP_URL . '/?page=issues', 'error', 'คุณไม่มีสิทธิ์ดำเนินการ');
        }

        $userId = intval($user['id']);
        $now    = date('Y-m-d H:i:s');
        $note   = (isset($_POST['note']) && is_string($_POST['note'])) ? trim($_POST['note']) : '';

        $centralSet = ($toStatus === 'sent_central') ? ", handled_by_central=1" : "";
        $ok = $this->db->query(
            "UPDATE issues SET status='$toStatus', updated_at='$now'$centralSet WHERE id=$id AND status='$fromStatus'"
        );
        if (!$ok || $this->db->affectedRows() < 1) {
            redirectWithFlash(APP_URL . '/?page=issues&action=detail&id=' . $id, 'error', 'อัปเดตสถานะไม่สำเร็จ หรือมีผู้อื่นดำเนินการไปแล้ว');
        }
        $this->issueModel->addLog($id, $actionLabel, $userId, $note);
        $this->notifyIssueChange($issue, $fromStatus, $toStatus, $userId);

        redirectWithFlash(APP_URL . '/?page=issues&action=detail&id=' . $id, 'success', 'อัปเดตสถานะสำเร็จ');
    }

    private function notifyIssueChange($issue, $fromStatus, $toStatus, $actorId) {
        $issueId   = intval($issue['id']);
        $ticket    = $issue['ticket_code'];
        $submitter = intval($issue['submitted_by']);

        if ($toStatus === 'sent_central') {
            $adminIds = Notification::getUsersByRole($this->db, 'admin', HQ_OFFICE);
            Notification::createForMultipleIssue($this->db, $adminIds, $issueId, 'issue_escalated',
                'มีเรื่องแจ้งปัญหาส่งมาให้ส่วนกลาง',
                'เรื่อง ' . $ticket . ' จาก ' . $issue['office_name'] . ' รอส่วนกลางรับเรื่องดำเนินการ');
            if ($submitter != $actorId) {
                Notification::createForIssue($this->db, $submitter, $issueId, 'issue_status',
                    'เรื่องของคุณถูกส่งต่อให้ส่วนกลาง',
                    'เรื่อง ' . $ticket . ' ถูกส่งต่อให้ส่วนกลางดำเนินการ');
            }
        } elseif ($fromStatus === 'pending' && $toStatus === 'in_progress') {
            if ($submitter != $actorId) {
                Notification::createForIssue($this->db, $submitter, $issueId, 'issue_status',
                    'เรื่องแจ้งปัญหาเริ่มดำเนินการแล้ว',
                    'เรื่อง ' . $ticket . ' กำลังดำเนินการแก้ไข');
            }
        } elseif ($fromStatus === 'sent_central' && $toStatus === 'in_progress') {
            if ($submitter != $actorId) {
                Notification::createForIssue($this->db, $submitter, $issueId, 'issue_status',
                    'ส่วนกลางรับเรื่องดำเนินการแล้ว',
                    'เรื่อง ' . $ticket . ' ส่วนกลางรับเรื่องและกำลังดำเนินการ');
            }
        } elseif ($toStatus === 'completed') {
            if ($submitter != $actorId) {
                Notification::createForIssue($this->db, $submitter, $issueId, 'issue_completed',
                    'เรื่องแจ้งปัญหาดำเนินการสำเร็จ',
                    'เรื่อง ' . $ticket . ' ดำเนินการแก้ไขเสร็จสิ้นแล้ว');
            }
        }
    }

    public function view_attachment() {
        Auth::requireLogin();
        $id    = isset($_GET['id']) ? intval($_GET['id']) : 0;
        $issue = $this->issueModel->getById($id);
        if (!$issue || empty($issue['attachment'])) {
            exit('ไม่พบไฟล์แนบ');
        }
        if (!$this->canViewIssue(Auth::currentUser(), $issue)) {
            exit('คุณไม่มีสิทธิ์เข้าถึงไฟล์นี้');
        }
        FileUpload::serve($issue['attachment'], $issue['attachment_name']);
    }

    public function ajax_list() {
        Auth::requireLogin();
        requireAjax();

        $user    = Auth::currentUser();
        $filters = $this->standardListFilters();

        extract($this->listData($user, $filters));

        include 'views/issues/_list_partial.php';
        exit;
    }
}
