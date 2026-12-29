<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\View;
use App\Models\Activity;
use App\Models\CentralOffice;
use App\Models\DatabaseSchema;
use App\Models\DisplayPhoto;
use App\Models\DeliverySchedule;
use App\Models\Farmer;
use App\Models\FarmerOrganization;
use App\Models\Location;
use App\Models\Notification;
use App\Models\OfflineDevice;
use App\Models\Report;
use App\Models\RecordVersion;
use App\Models\Signatory;
use App\Models\SupportTicket;
use App\Models\SystemSetting;
use App\Models\SyncQueue;
use App\Models\Transaction;
use App\Models\User;

final class DashboardController
{
    private const ROLES = ['System Admin', 'Manager', 'Warehouse Personnel', 'Read-Only User'];

    public function __construct()
    {
        User::migrateLegacyRoles();
        $legacyRoles = [
            'Super Admin' => 'System Admin',
            'Regional/Branch Manager' => 'Manager',
            'Warehouse Supervisor' => 'Warehouse Personnel',
            'Viewer' => 'Read-Only User',
        ];
        if (isset($_SESSION['role'], $legacyRoles[$_SESSION['role']])) {
            $_SESSION['role'] = $legacyRoles[$_SESSION['role']];
        }
        if (!empty($_SESSION['user_id'])) {
            $current = User::find((int) $_SESSION['user_id']);
            if (!$current || (int) $current['is_active'] !== 1
                || !hash_equals(\App\Models\DatabaseBackup::epoch(), (string) ($_SESSION['database_restore_epoch'] ?? ''))
                || !hash_equals(hash('sha256', $current['password_hash']), (string) ($_SESSION['password_fingerprint'] ?? ''))) {
                $this->clearAuthenticationSession();
            } else {
                $_SESSION['role'] = $current['role'];
                $_SESSION['user'] = $current['full_name'];
            }
        }
        if (!empty($_SESSION['user_id'])) {
            SupportTicket::processAutoClosures();
        }
    }

    public function index(): void
    {
        View::render('dashboard', [
            'title' => "Farmer's Who Sold Palay to NFA",
            'alert' => $this->pullFlash(),
            'slides' => DisplayPhoto::slides(),
            'displaySettings' => DisplayPhoto::settings(),
        ]);
    }

    public function privateMedia(string $path): void
    {
        if (!$this->isAuthenticated()
            || !preg_match('#^assets/uploads/(?:farmers/|support/|profile-)[A-Za-z0-9._-]+\.(?:jpg|jpeg|png|webp)$#D', $path)) {
            http_response_code(403);
            return;
        }
        if (str_starts_with($path, 'assets/uploads/farmers/')
            && !in_array($_SESSION['role'], ['System Admin', 'Manager', 'Warehouse Personnel'], true)) {
            http_response_code(403);
            return;
        }
        if (str_starts_with($path, 'assets/uploads/support/')) {
            $stmt = \App\Core\Database::connection()->prepare('SELECT id FROM support_tickets WHERE screenshot_path = :path LIMIT 1');
            $stmt->execute(['path' => $path]);
            $ticketId = (int) $stmt->fetchColumn();
            if (!$ticketId || !SupportTicket::findVisibleTo($ticketId, (int) $_SESSION['user_id'], (string) $_SESSION['role'])) {
                http_response_code(403);
                return;
            }
        }
        $file = realpath(BASE_PATH . '/' . $path);
        $root = realpath(BASE_PATH . '/assets/uploads');
        if (!$file || !$root || !str_starts_with($file, $root . DIRECTORY_SEPARATOR) || !is_file($file)) {
            http_response_code(404);
            return;
        }
        $mime = mime_content_type($file);
        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            http_response_code(403);
            return;
        }
        header('Content-Type: ' . $mime);
        header('Content-Length: ' . filesize($file));
        readfile($file);
    }

    public function records(array $filters): void
    {
        if (!$this->authorizeRecords()) {
            return;
        }

        View::render('records', [
            'title' => 'Record Viewing',
            'alert' => $this->pullFlash(),
        ]);
    }

    public function farmerRecords(array $filters): void
    {
        if (!$this->authorizeRecords()) {
            return;
        }

        $filters = $this->withUserLocationDefaults($filters);

        View::render('records', [
            'title' => 'Farmers Records',
            'alert' => $this->pullFlash(),
            'mode' => 'farmers',
            'farmers' => Farmer::search($filters),
            'selectedFarmer' => !empty($filters['farmer_id']) ? Farmer::find((int) $filters['farmer_id']) : null,
            'filters' => $filters,
            'regions' => Location::regions(),
            'branches' => Location::branches(),
            'provinces' => Location::provinces(),
            'warehouses' => Location::warehouses(),
        ]);
    }

    public function farmerView(array $filters): void
    {
        if (!$this->authorizeRecords()) {
            return;
        }

        $farmer = !empty($filters['id']) ? Farmer::find((int) $filters['id']) : null;

        View::render('farmer-view', [
            'title' => 'Farmer Profile',
            'alert' => $this->pullFlash(),
            'farmer' => $farmer,
            'versions' => $farmer ? RecordVersion::forRecord('farmer', (int) $farmer['id']) : [],
            'farmerOrganizations' => FarmerOrganization::all(),
            'possibleDuplicateWarningsEnabled' => SystemSetting::possibleDuplicateWarningsEnabled(),
        ]);
    }

    public function transactionRecords(array $filters): void
    {
        if (!$this->authorizeRecords()) {
            return;
        }

        $filters = $this->withUserLocationDefaults($filters);

        View::render('records', [
            'title' => 'Transaction Records',
            'alert' => $this->pullFlash(),
            'mode' => 'transactions',
            'transactions' => Transaction::search($filters),
            'selectedTransaction' => !empty($filters['transaction_id']) ? Transaction::find((int) $filters['transaction_id']) : null,
            'versions' => !empty($filters['transaction_id']) ? RecordVersion::forRecord('transaction', (int) $filters['transaction_id']) : [],
            'filters' => $filters,
            'regions' => Location::regions(),
            'branches' => Location::branches(),
            'provinces' => Location::provinces(),
            'warehouses' => Location::warehouses(),
        ]);
    }

    public function notifications(): void
    {
        if (!$this->authorizeAuthenticated()) {
            return;
        }

        View::render('notifications', [
            'title' => 'Notifications',
            'alert' => $this->pullFlash(),
            'notifications' => Notification::forUser((int) $_SESSION['user_id']),
            'preferences' => Notification::preferencesForUser((int) $_SESSION['user_id']),
        ]);
    }

    public function saveNotificationPreferences(array $payload): void
    {
        if (!$this->authorizeAuthenticated()) return;
        Notification::savePreferences((int) $_SESSION['user_id'], $payload);
        $this->flash('success', 'Notification settings saved.');
        $this->redirect('?page=notifications');
    }

    public function encodeFarmer(): void
    {
        if (!$this->authorizeEncode()) {
            return;
        }

        View::render('encode-farmer', [
            'title' => 'Encode Farmer Profile',
            'alert' => $this->pullFlash(),
            'nextFarmerKey' => Farmer::nextKeyPreview(),
            'locationDefaults' => $this->currentUserLocationValues(),
            'farmerOrganizations' => FarmerOrganization::all(),
            'possibleDuplicateWarningsEnabled' => SystemSetting::possibleDuplicateWarningsEnabled(),
        ]);
    }

    public function individualDelivery(): void
    {
        if (!$this->authorizeEncode()) {
            return;
        }

        $transaction = !empty($_GET['transaction_id']) ? Transaction::find((int) $_GET['transaction_id']) : null;
        $retryTransaction = $this->pullTransactionRetry('Individual', (int) ($transaction['id'] ?? 0));
        $scheduledDelivery = !$transaction && !empty($_GET['schedule_id']) ? DeliverySchedule::find((int) $_GET['schedule_id']) : null;
        if ($scheduledDelivery && !$this->canAccessDeliverySchedule($scheduledDelivery)) {
            $this->flash('danger', 'That delivery schedule belongs to another facility.');
            $this->redirect('?page=delivery-schedules');
            return;
        }
        $locationDefaults = $this->transactionLocationValues($transaction);
        if ($retryTransaction) {
            foreach (['region_id', 'branch_id', 'province_id', 'warehouse_id'] as $key) {
                if (isset($retryTransaction[$key])) $locationDefaults[$key] = $retryTransaction[$key];
            }
        }
        if ($scheduledDelivery) {
            foreach (['region_id', 'branch_id', 'province_id', 'warehouse_id'] as $key) {
                if (!empty($scheduledDelivery[$key])) $locationDefaults[$key] = $scheduledDelivery[$key];
            }
        }
        View::render('delivery-individual', [
            'title' => 'Individual Delivery',
            'alert' => $this->pullFlash(),
            'farmers' => Farmer::all(),
            'locationDefaults' => $locationDefaults,
            'transaction' => $transaction,
            'retryTransaction' => $retryTransaction,
            'scheduledDelivery' => $scheduledDelivery,
            'versions' => $transaction ? RecordVersion::forRecord('transaction', (int) $transaction['id']) : [],
            'possibleDuplicateWarningsEnabled' => SystemSetting::possibleDuplicateWarningsEnabled(),
        ]);
    }

    public function organizationDelivery(): void
    {
        if (!$this->authorizeEncode()) {
            return;
        }

        $transaction = !empty($_GET['transaction_id']) ? Transaction::find((int) $_GET['transaction_id']) : null;
        $retryTransaction = $this->pullTransactionRetry('Farmer Organization', (int) ($transaction['id'] ?? 0));
        $scheduledDelivery = !$transaction && !empty($_GET['schedule_id']) ? DeliverySchedule::find((int) $_GET['schedule_id']) : null;
        if ($scheduledDelivery && !$this->canAccessDeliverySchedule($scheduledDelivery)) {
            $this->flash('danger', 'That delivery schedule belongs to another facility.');
            $this->redirect('?page=delivery-schedules');
            return;
        }
        $locationDefaults = $this->transactionLocationValues($transaction);
        if ($retryTransaction) {
            foreach (['region_id', 'branch_id', 'province_id', 'warehouse_id'] as $key) {
                if (isset($retryTransaction[$key])) $locationDefaults[$key] = $retryTransaction[$key];
            }
        }
        if ($scheduledDelivery) {
            foreach (['region_id', 'branch_id', 'province_id', 'warehouse_id'] as $key) {
                if (!empty($scheduledDelivery[$key])) $locationDefaults[$key] = $scheduledDelivery[$key];
            }
        }
        View::render('delivery-organization', [
            'title' => 'Farmers Organization Delivery',
            'alert' => $this->pullFlash(),
            'farmers' => Farmer::all(),
            'farmerOrganizations' => FarmerOrganization::all(),
            'locationDefaults' => $locationDefaults,
            'transaction' => $transaction,
            'retryTransaction' => $retryTransaction,
            'scheduledDelivery' => $scheduledDelivery,
            'versions' => $transaction ? RecordVersion::forRecord('transaction', (int) $transaction['id']) : [],
            'possibleDuplicateWarningsEnabled' => SystemSetting::possibleDuplicateWarningsEnabled(),
        ]);
    }

    public function deliverySchedules(array $filters): void
    {
        if (!$this->authorizeDeliverySchedule()) return;
        $month = (string) ($filters['month'] ?? date('Y-m'));
        if (!preg_match('/^\\d{4}-(0[1-9]|1[0-2])$/', $month)) $month = date('Y-m');
        $location = $this->currentUserLocationValues();
        $isSystemAdmin = ($_SESSION['role'] ?? '') === 'System Admin';
        if (!$isSystemAdmin && empty($location['warehouse_id'])) {
            $this->flash('warning', 'Your account must be assigned to a facility before you can use the shared delivery calendar.');
            $this->redirect('?page=account');
            return;
        }
        if ($isSystemAdmin && empty($location['warehouse_id'])) {
            foreach (Location::libraryRows() as $candidate) {
                if (empty($candidate['warehouse_id'])) continue;
                if (!empty($location['region_id']) && (string) $location['region_id'] !== (string) $candidate['region_id']) continue;
                if (!empty($location['branch_id']) && (string) $location['branch_id'] !== (string) $candidate['branch_id']) continue;
                if (!empty($location['province_id']) && (string) $location['province_id'] !== (string) $candidate['province_id']) continue;
                foreach (['region_id', 'branch_id', 'province_id', 'warehouse_id'] as $key) $location[$key] = $candidate[$key];
                break;
            }
        }
        $warehouseId = !empty($location['warehouse_id']) ? (int) $location['warehouse_id'] : Location::defaultWarehouseId();
        $calendarFacilityName = '';
        foreach (Location::warehouses() as $warehouse) {
            if ((int) $warehouse['id'] === (int) $warehouseId) {
                $calendarFacilityName = (string) $warehouse['name'];
                break;
            }
        }
        View::render('delivery-schedules', [
            'title' => 'Delivery Schedules',
            'alert' => $this->pullFlash(),
            'month' => $month,
            'farmers' => Farmer::all(),
            'farmerOrganizations' => FarmerOrganization::all(),
            'schedules' => DeliverySchedule::forMonth($month, $warehouseId),
            'dayStatuses' => DeliverySchedule::dayStatuses($month, $warehouseId),
            'allDayStatuses' => DeliverySchedule::allDayStatuses($month),
            'calendarWarehouseId' => $warehouseId,
            'calendarFacilityName' => $calendarFacilityName,
            'lockScheduleFacility' => !$isSystemAdmin,
            'locationDefaults' => $location,
            'openDate' => preg_match('/^\\d{4}-\\d{2}-\\d{2}$/', (string) ($filters['open_date'] ?? '')) ? (string) $filters['open_date'] : '',
            'activeScheduleTab' => ($filters['tab'] ?? '') === 'list' ? 'list' : 'schedule',
        ]);
    }

    public function storeDeliverySchedule(array $payload): void
    {
        if (!$this->authorizeDeliverySchedule()) return;
        $date = $this->clean($payload['schedule_date'] ?? '');
        try {
            $warehouseId = ($_SESSION['role'] ?? '') === 'System Admin'
                ? (int) ($payload['warehouse_id'] ?? 0)
                : $this->assignedDeliveryScheduleWarehouseId();
            if ($warehouseId <= 0) throw new \DomainException('Your account is not assigned to a delivery facility.');
            $id = DeliverySchedule::create([
                'schedule_date' => $date,
                'seller_type' => $this->clean($payload['seller_type'] ?? 'Individual'),
                'farmer_record_type' => $this->clean($payload['farmer_record_type'] ?? 'Enrolled'),
                'farmer_id' => (int) ($payload['farmer_id'] ?? 0),
                'temporary_name' => $this->clean($payload['temporary_name'] ?? ''),
                'temporary_address' => $this->clean($payload['temporary_address'] ?? ''),
                'temporary_contact_number' => $this->clean($payload['temporary_contact_number'] ?? ''),
                'farmer_organization_id' => (int) ($payload['farmer_organization_id'] ?? 0),
                'temporary_organization_name' => $this->clean($payload['temporary_organization_name'] ?? ''),
                'representative_name' => $this->clean($payload['representative_name'] ?? ''),
                'expected_bags' => $this->clean($payload['expected_bags'] ?? ''),
                'warehouse_id' => $warehouseId,
            ]);
            Activity::add('Delivery scheduled for ' . $date . '.');
            $this->flash('success', 'Delivery scheduled. Your confirmation is ready to preview or print.');
            $this->redirect('?page=delivery-schedule-confirmation&id=' . $id);
        } catch (\DomainException $e) { $this->flash('danger', $e->getMessage()); $this->redirect('?page=delivery-schedules&month=' . substr($date, 0, 7)); }
        catch (\Throwable $e) {
            $report = $this->captureUnexpectedError($e, 'Saving a delivery schedule');
            $this->flash('danger', 'The delivery schedule could not be saved. Review the error prompt for the exact cause. Reference: ' . $report['reference'] . '.');
            $this->redirect('?page=delivery-schedules');
        }
    }

    public function deliveryScheduleConfirmation(array $filters): void
    {
        if (!$this->authorizeDeliverySchedule()) return;
        $schedule = DeliverySchedule::find((int) ($filters['id'] ?? 0));
        if (!$schedule) { $this->flash('danger', 'The delivery schedule was not found.'); $this->redirect('?page=delivery-schedules'); return; }
        if (!$this->canAccessDeliverySchedule($schedule)) {
            $this->flash('danger', 'That delivery schedule belongs to another facility.');
            $this->redirect('?page=delivery-schedules');
            return;
        }
        $printLanguage = ($filters['language'] ?? 'tl') === 'en' ? 'en' : 'tl';
        View::render('delivery-schedule-confirmation', [
            'title' => 'Delivery Schedule Confirmation',
            'alert' => $this->pullFlash(),
            'schedule' => $schedule,
            'printLanguage' => $printLanguage,
        ]);
    }

    public function deliverySchedulePublicStatus(array $filters): void
    {
        if (!headers_sent()) {
            header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
            header('Pragma: no-cache');
            header('Referrer-Policy: no-referrer');
            header('X-Robots-Tag: noindex, nofollow, noarchive');
        }

        $schedule = DeliverySchedule::findPublicStatus($this->clean($filters['token'] ?? ''));
        if (!$schedule) {
            http_response_code(404);
        }

        View::renderPublic('delivery-schedule-status', [
            'title' => $schedule ? 'Appointment Status' : 'Appointment Not Found',
            'schedule' => $schedule,
        ]);
    }

    public function updateDeliveryScheduleStatus(array $payload): void
    {
        if (!$this->authorizeDeliverySchedule()) return;
        $id = (int) ($payload['schedule_id'] ?? 0);
        $requested = $this->clean($payload['schedule_status'] ?? '');
        $statuses = ['completed' => 'Completed', 'rescheduled' => 'Rescheduled', 'no-show' => 'No-show'];

        try {
            $existingSchedule = DeliverySchedule::find($id);
            if (!$existingSchedule) throw new \DomainException('The delivery schedule was not found.');
            if (!$this->canAccessDeliverySchedule($existingSchedule)) throw new \DomainException('That delivery schedule belongs to another facility.');
            $schedule = DeliverySchedule::updateStatus($id, $statuses[$requested] ?? '');
            if (!$schedule) throw new \DomainException('The delivery schedule was not found.');
            Activity::add('Delivery schedule reference ' . $schedule['confirmation_code'] . ' marked ' . strtolower($schedule['status']) . '.');
            if ($schedule['status'] === 'Completed') {
                $this->flash('success', "Schedule marked completed. Record the farmer's actual delivery details.");
                $deliveryPage = ($schedule['seller_type'] ?? 'Individual') === 'Farmer Organization' ? 'organization-delivery' : 'individual-delivery';
                $this->redirect('?page=' . $deliveryPage . '&schedule_id=' . $id);
                return;
            }
            $this->flash('success', 'Schedule marked ' . strtolower($schedule['status']) . '.');
            $this->redirect('?page=delivery-schedules&month=' . substr((string) $schedule['schedule_date'], 0, 7) . '&open_date=' . rawurlencode((string) $schedule['schedule_date']) . '&tab=list');
        } catch (\DomainException $e) {
            $this->flash('danger', $e->getMessage());
            $this->redirect('?page=delivery-schedules');
        } catch (\Throwable $e) {
            $report = $this->captureUnexpectedError($e, 'Updating a delivery schedule status');
            $this->flash('danger', 'The schedule status could not be updated. Review the error prompt for the exact cause. Reference: ' . $report['reference'] . '.');
            $this->redirect('?page=delivery-schedules');
        }
    }

    public function updateDeliveryScheduleDayStatus(array $payload): void
    {
        header('Content-Type: application/json');
        if (!$this->authorizeDeliverySchedule()) return;
        $date = $this->clean($payload['schedule_date'] ?? '');
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        $warehouseId = ($_SESSION['role'] ?? '') === 'System Admin'
            ? (int) ($payload['warehouse_id'] ?? 0)
            : $this->assignedDeliveryScheduleWarehouseId();
        if (!$parsed || $parsed->format('Y-m-d') !== $date || $warehouseId <= 0) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'Select a valid date and facility.']);
            return;
        }
        try {
            $status = !empty($payload['no_slots']) ? 'Full' : 'Vacant';
            DeliverySchedule::setDayStatus($date, $warehouseId, $status);
            echo json_encode(['success' => true, 'status' => $status]);
        } catch (\Throwable $e) {
            $report = $this->captureUnexpectedError($e, 'Updating a delivery-day slot setting', false);
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => $report['summary'], 'error_report' => $report]);
        }
    }

    public function reports(array $filters): void
    {
        if (!$this->authorizeAuthenticated()) {
            return;
        }

        $view = $filters['view'] ?? 'summary';
        $filters = $this->withUserLocationDefaults($filters);
        $filters = $this->withCurrentYearDateDefaults($filters);
        $scope = $filters['scope'] ?? 'region';
        $allowedReportFormats = ['default', 'branch_region', 'province_summary', 'sdd_summary', 'monthly_sdd_summary', 'full_list_fsr', 'ip_group_delivery'];
        $requestedReportFormat = $filters['report_format'] ?? 'default';
        $reportFormat = in_array($requestedReportFormat, $allowedReportFormats, true)
            ? $requestedReportFormat
            : 'default';
        $locationHierarchy = Location::reportingHierarchy();

        View::render('reports', [
            'title' => $view === 'sectoral' ? 'Sex Disaggregated Data Analytics' : 'Reports',
            'alert' => $this->pullFlash(),
            'view' => $view,
            'scope' => $scope,
            'reportFormat' => $reportFormat,
            'rows' => match ($reportFormat) {
                'branch_region' => Report::summaryByBranchRegion($filters),
                'province_summary' => Report::summaryByProvince($filters),
                'sdd_summary' => Report::sddSummary($filters),
                'monthly_sdd_summary' => Report::monthlySddSummary($filters),
                'full_list_fsr' => [
                    'individual' => Report::fullListIndividual($filters),
                    'organizations' => Report::fullListFarmerOrganizations($filters),
                ],
                'ip_group_delivery' => Report::ipGroupDeliveries($filters),
                default => Report::summary($scope, $filters),
            },
            'filters' => $filters,
            'locationHierarchy' => $locationHierarchy,
            'locationRegions' => $locationHierarchy['regions'],
            'locationBranches' => $locationHierarchy['branches'],
            'locationProvinces' => $locationHierarchy['provinces'],
            'locationWarehouses' => $locationHierarchy['warehouses'],
            'sectoralScore' => $view === 'sectoral' ? Report::sectoralScore($filters) : null,
            'signatories' => $this->isReadOnlyUser() ? [] : Signatory::forUser((int) $_SESSION['user_id']),
        ]);
    }

    public function reportSettings(): void
    {
        if (!$this->authorizeSignatories()) {
            return;
        }

        View::render('report-settings', [
            'title' => 'Report Settings',
            'alert' => $this->pullFlash(),
            'signatories' => Signatory::forUser((int) $_SESSION['user_id']),
        ]);
    }

    public function storeSignatories(array $payload): void
    {
        if (!$this->authorizeSignatories()) {
            return;
        }

        $names = $this->arrayValue($payload['full_name'] ?? []);
        $designations = $this->arrayValue($payload['designation'] ?? []);
        $saved = 0;
        foreach ($names as $index => $fullName) {
            $designation = $designations[$index] ?? '';
            if ($fullName === '' && $designation === '') {
                continue;
            }
            if ($fullName === '' || $designation === '') {
                $this->flash('danger', 'Every signatory requires both a full name and designation.');
                $this->redirect('?page=report-settings');
                return;
            }

            Signatory::create((int) $_SESSION['user_id'], $fullName, $designation);
            $saved++;
        }

        $this->flash($saved > 0 ? 'success' : 'warning', $saved > 0 ? "{$saved} signatory record(s) saved." : 'Enter at least one signatory.');
        $this->redirect('?page=report-settings');
    }

    public function updateSignatory(array $payload): void
    {
        if (!$this->authorizeSignatories()) {
            return;
        }

        $id = (int) ($payload['id'] ?? 0);
        $fullName = $this->clean($payload['full_name'] ?? '');
        $designation = $this->clean($payload['designation'] ?? '');
        if ($id <= 0 || $fullName === '' || $designation === '') {
            $this->flash('danger', 'Full name and designation are required.');
        } else {
            Signatory::update($id, (int) $_SESSION['user_id'], $fullName, $designation);
            $this->flash('success', 'Signatory updated.');
        }
        $this->redirect('?page=report-settings');
    }

    public function deleteSignatory(array $payload): void
    {
        if (!$this->authorizeSignatories()) {
            return;
        }

        Signatory::delete((int) ($payload['id'] ?? 0), (int) $_SESSION['user_id']);
        $this->flash('success', 'Signatory removed from your account.');
        $this->redirect('?page=report-settings');
    }

    public function sectoralReport(array $filters): void
    {
        if (!$this->authorizeAuthenticated()) {
            return;
        }

        $filters = $this->withUserLocationDefaults($filters);
        $locationHierarchy = Location::reportingHierarchy();

        View::render('sectoral-report', [
            'title' => 'Sex Disaggregated Data Analytics',
            'alert' => $this->pullFlash(),
            'filters' => $filters,
            'locationHierarchy' => $locationHierarchy,
            'locationRegions' => $locationHierarchy['regions'],
            'locationBranches' => $locationHierarchy['branches'],
            'locationProvinces' => $locationHierarchy['provinces'],
            'locationWarehouses' => $locationHierarchy['warehouses'],
            'sectoralScore' => Report::sectoralScore($filters),
        ]);
    }

    public function account(): void
    {
        if (!$this->authorizeAuthenticated()) {
            return;
        }

        if ($this->isReadOnlyUser()) {
            $this->flash('danger', 'Read-Only User accounts can only access Reports.');
            $this->redirect('?page=reports');
            return;
        }

        $user = !empty($_SESSION['user_id']) ? User::find((int) $_SESSION['user_id']) : null;

        View::render('account', [
            'title' => 'Account Management',
            'alert' => $this->pullFlash(),
            'user' => $user,
            'offlineDevices' => $user ? OfflineDevice::forUser((int) $user['id']) : [],
        ]);
    }

    public function users(): void
    {
        if (($_SESSION['role'] ?? '') !== 'System Admin') {
            $this->flash('danger', 'Only System Admin can manage user access.');
            $this->redirect();
            return;
        }

        View::render('users', [
            'title' => 'User Control Management',
            'alert' => $this->pullFlash(),
            'users' => User::all(),
            'auditLogs' => Activity::auditLogs(),
            'roles' => self::ROLES,
            'offlineDevices' => OfflineDevice::all(),
            'offlineSubmissions' => OfflineDevice::submissions(),
        ]);
    }

    public function userProfile(): void
    {
        if (!$this->authorizeUserProfile()) return;
        $profile = User::find((int) ($_GET['id'] ?? 0));
        if (!$profile) {
            $this->flash('danger', 'User was not found.');
            $this->redirect('?page=users');
            return;
        }
        $draft = $_SESSION['admin_profile_draft'] ?? [];
        unset($_SESSION['admin_profile_draft']);
        if (($draft['id'] ?? 0) === (int) $profile['id']) $profile = array_replace($profile, $draft['values']);
        View::render('user-profile', ['title'=>'User Profile', 'alert'=>$this->pullFlash(), 'profile'=>$profile]);
    }

    private function authorizeUserProfile(): bool
    {
        if (!$this->authorizeAuthenticated()) return false;
        if (($_SESSION['role'] ?? '') !== 'System Admin') {
            $this->flash('danger', 'Only System Admin can view or edit user profiles.');
            $this->redirect();
            return false;
        }
        return true;
    }

    public function updateUserProfile(array $payload, array $files): void
    {
        if (!$this->authorizeUserProfile()) return;
        $id = (int) ($payload['user_id'] ?? 0);
        $profile = User::find($id);
        if (!$profile) {
            $this->flash('danger', 'User was not found.');
            $this->redirect('?page=users');
            return;
        }
        $data = [];
        $error = '';
        foreach (['full_name'=>160,'email'=>160,'contact_number'=>40,'designation'=>120] as $field=>$limit) {
            $data[$field] = $this->clean($payload[$field] ?? '');
            if (mb_strlen($data[$field]) > $limit) $error = 'One or more profile fields exceed the allowed length.';
        }
        if ($data['full_name'] === '' || !filter_var($data['email'], FILTER_VALIDATE_EMAIL)) $error = 'Enter a full name and a valid email address.';
        $data['office_scope'] = $this->clean($payload['office_scope'] ?? '');
        if (!in_array($data['office_scope'], ['field','central'], true)) $error = 'Select a valid office type.';
        $levels = $data['office_scope'] === 'central'
            ? [['central_department_id', CentralOffice::departments(), null], ['central_division_id', CentralOffice::divisions(), 'department_id'], ['central_unit_id', CentralOffice::units(), 'division_id']]
            : [['region_id', Location::regions(), null], ['branch_id', Location::branches(), 'region_id'], ['province_id', Location::provinces(), 'branch_id'], ['warehouse_id', Location::warehouses(), 'province_id']];
        foreach (['region_id','branch_id','province_id','warehouse_id','central_department_id','central_division_id','central_unit_id'] as $field) $data[$field] = null;
        $parent = null;
        foreach ($levels as [$field, $options, $parentField]) {
            $value = $this->clean($payload[$field] ?? '');
            $selected = null;
            if ($value !== '') {
                foreach ($options as $option) if ((string) $option['id'] === $value) $selected = $option;
                if (!$selected || ($parentField !== null && (!$parent || (int) $selected[$parentField] !== $parent))) $error = 'Select a valid office assignment with matching parent offices.';
                $data[$field] = $selected ? (int) $selected['id'] : null;
            }
            $parent = $data[$field];
        }
        if ($error === '' && isset($files['profile_image']) && ($files['profile_image']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $data['profile_image'] = $this->saveProfileImage($files['profile_image']);
            if (!$data['profile_image']) $error = 'Choose a JPG, PNG, or WebP profile image up to 8 MB.';
        }
        if ($error === '') {
            try { User::updateAdminProfile($id, $data); }
            catch (\PDOException $exception) {
                if ($exception->getCode() !== '23000') throw $exception;
                $error = 'This email is already assigned to another user, or the office assignment is no longer available.';
            }
        }
        if ($error !== '') {
            unset($data['profile_image']);
            $_SESSION['admin_profile_draft'] = ['id'=>$id, 'values'=>$data];
            $this->flash('danger', $error);
        } else {
            if ($id === (int) $_SESSION['user_id']) {
                $_SESSION['user'] = $data['full_name'];
                if (!empty($data['profile_image'])) $_SESSION['profile_image'] = $data['profile_image'];
                $_SESSION['default_location'] = User::locationLabel(User::find($id));
            }
            Activity::add('System Admin updated profile for user ' . $profile['username'] . ' (#' . $id . ').');
            $this->flash('success', 'User profile updated.');
        }
        $this->redirect('?page=user-profile&id=' . $id);
    }

    public function enrollOfflineDevice(array $payload): void
    {
        header('Content-Type: application/json');
        if (!$this->authorizeEncode()) return;
        $deviceId = $this->clean($payload['device_id'] ?? '');
        $deviceName = $this->clean($payload['device_name'] ?? '');
        if (preg_match('/^[A-Za-z0-9_-]{16,128}$/', $deviceId) !== 1 || $deviceName === '' || strlen($deviceName) > 160) {
            http_response_code(422); echo json_encode(['success' => false, 'message' => 'This device registration is invalid.']); return;
        }
        try {
            $authorization = OfflineDevice::issue((int) $_SESSION['user_id'], $deviceId, $deviceName);
            Activity::add('Offline device enrolled: ' . $deviceName . '.');
            echo json_encode(['success' => true, 'authorization' => $authorization]);
        } catch (\Throwable $error) {
            http_response_code(500); echo json_encode(['success' => false, 'message' => 'The offline device could not be enrolled.']);
        }
    }

    public function revokeOfflineDevice(array $payload): void
    {
        if (($_SESSION['role'] ?? '') !== 'System Admin') { $this->flash('danger', 'Only System Admin can revoke offline devices.'); $this->redirect('?page=users'); return; }
        $revoked = OfflineDevice::revoke((int) ($payload['device_id'] ?? 0));
        Activity::add($revoked ? 'Offline device authorization revoked.' : 'Offline device authorization was already inactive.');
        $this->flash($revoked ? 'success' : 'warning', $revoked ? 'Offline device access revoked.' : 'This offline device was already inactive.');
        $this->redirect('?page=users#offline-devices');
    }

    public function validateOfflineDevice(array $payload): void
    {
        header('Content-Type: application/json');
        if (!$this->authorizeEncode()) return;
        $authorization = OfflineDevice::validate((int) $_SESSION['user_id'], $this->clean($payload['device_id'] ?? ''), (string) ($payload['authorization_token'] ?? ''));
        if (!$authorization) { http_response_code(403); echo json_encode(['success' => false, 'message' => 'This offline device is expired, revoked, or no longer authorized.']); return; }
        echo json_encode(['success' => true, 'authorization' => $authorization]);
    }

    public function reserveOfflineSubmission(array $payload): void
    {
        header('Content-Type: application/json');
        if (!$this->authorizeEncode()) return;
        $authorization = OfflineDevice::validate((int) $_SESSION['user_id'], $this->clean($payload['device_id'] ?? ''), (string) ($payload['authorization_token'] ?? ''));
        $submissionId = $this->clean($payload['submission_id'] ?? '');
        $action = $this->clean($payload['submission_action'] ?? '');
        if (!$authorization || preg_match('/^desktop-[A-Za-z0-9-]{12,128}$/', $submissionId) !== 1 || $action === '') { http_response_code(403); echo json_encode(['success' => false, 'message' => 'The offline submission was not authorized.']); return; }
        $reservation = OfflineDevice::reserveSubmission($authorization, $submissionId, $action);
        echo json_encode(['success' => true, 'state' => $reservation['state']]);
    }

    public function completeOfflineSubmission(array $payload): void
    {
        header('Content-Type: application/json');
        if (!$this->authorizeEncode()) return;
        $authorization = OfflineDevice::validate((int) $_SESSION['user_id'], $this->clean($payload['device_id'] ?? ''), (string) ($payload['authorization_token'] ?? ''));
        $submissionId = $this->clean($payload['submission_id'] ?? '');
        if (!$authorization || preg_match('/^desktop-[A-Za-z0-9-]{12,128}$/', $submissionId) !== 1) { http_response_code(403); echo json_encode(['success' => false, 'message' => 'The offline submission could not be completed.']); return; }
        echo json_encode(['success' => OfflineDevice::completeSubmission($authorization, $submissionId)]);
    }

    public function databaseManagement(array $filters): void
    {
        $query = '?page=system-maintenance&tab=database';
        if (!empty($filters['table'])) {
            $query .= '&table=' . rawurlencode((string) $filters['table']);
        }
        $this->redirect($query);
    }

    public function systemMaintenance(array $filters): void
    {
        if (($_SESSION['role'] ?? '') !== 'System Admin') {
            $this->flash('danger', 'Only System Admin can access system maintenance.');
            $this->redirect();
            return;
        }

        $tables = DatabaseSchema::tables();
        $selectedTable = trim((string) ($filters['table'] ?? ''));
        $schema = $selectedTable !== '' ? DatabaseSchema::describe($selectedTable) : null;

        $activeTab = ($filters['tab'] ?? '') === 'database' ? 'database' : 'maintenance';
        $cleanupScope = is_string($filters['cleanup_scope'] ?? null) ? $filters['cleanup_scope'] : 'range';
        $cleanupFrom = is_string($filters['cleanup_from'] ?? null) ? $filters['cleanup_from'] : '';
        $cleanupTo = is_string($filters['cleanup_to'] ?? null) ? $filters['cleanup_to'] : '';
        $cleanupCount = null;
        $cleanupError = '';
        if (isset($filters['cleanup_preview'])) {
            try {
                $cleanupCount = Notification::cleanupCount($cleanupScope, $cleanupFrom, $cleanupTo);
            } catch (\InvalidArgumentException $error) {
                $cleanupError = $error->getMessage();
            }
        }
        View::render('system-maintenance', [
            'title' => 'System Maintenance',
            'alert' => $this->pullFlash(),
            'activeTab' => $activeTab,
            'backupWizard' => true,
            'maintenanceModeEnabled' => SystemSetting::maintenanceModeEnabled(),
            'maintenanceSchedule' => SystemSetting::maintenanceSchedule(),
            'encodingEnabled' => SystemSetting::moduleEnabled('encoding'),
            'deliveryScheduleEnabled' => SystemSetting::moduleEnabled('delivery_schedule'),
            'allowNoControlNumberTransactions' => SystemSetting::allowsNoControlNumberTransactions(),
            'allowAnnualBagLimitExceeded' => SystemSetting::allowsAnnualBagLimitExceeded(),
            'possibleDuplicateWarningsEnabled' => SystemSetting::possibleDuplicateWarningsEnabled(),
            'annualBagLimitExceededDetails' => Transaction::annualBagLimitExceededDetails(),
            'tables' => $tables,
            'selectedTable' => $selectedTable,
            'schema' => $schema,
            'notificationTotal' => Notification::cleanupCount(),
            'cleanupScope' => $cleanupScope,
            'cleanupFrom' => $cleanupFrom,
            'cleanupTo' => $cleanupTo,
            'cleanupCount' => $cleanupCount,
            'cleanupError' => $cleanupError,
        ]);
    }

    public function cleanupNotifications(array $payload): void
    {
        if (!$this->authorizeAuthenticated()) return;
        if (($_SESSION['role'] ?? '') !== 'System Admin') {
            $this->flash('danger', 'Only System Admin can delete notifications for all users.');
            $this->redirect();
            return;
        }
        try {
            if (($payload['confirm_cleanup'] ?? '') !== '1') {
                throw new \InvalidArgumentException('Preview the notification cleanup before confirming deletion.');
            }
            $scope = is_string($payload['cleanup_scope'] ?? null) ? $payload['cleanup_scope'] : '';
            $from = is_string($payload['cleanup_from'] ?? null) ? $payload['cleanup_from'] : '';
            $to = is_string($payload['cleanup_to'] ?? null) ? $payload['cleanup_to'] : '';
            $deleted = Notification::cleanupForAllUsers($scope, $from, $to, (int) $_SESSION['user_id']);
            $this->flash('success', number_format($deleted) . ' notification(s) permanently deleted for all users.');
        } catch (\InvalidArgumentException $error) {
            $this->flash('danger', $error->getMessage());
        } catch (\Throwable $error) {
            error_log('Notification cleanup failed: ' . $error->getMessage());
            $this->flash('danger', 'Notification cleanup failed. No notifications were deleted. Please try again.');
        }
        $this->redirect('?page=system-maintenance&tab=database');
    }

    public function displaySettings(): void
    {
        if (($_SESSION['role'] ?? '') !== 'System Admin') {
            $this->flash('danger', 'Only System Admin can manage the landing page display.');
            $this->redirect();
            return;
        }

        View::render('display-settings', [
            'title' => 'Display Settings',
            'alert' => $this->pullFlash(),
            'settings' => DisplayPhoto::settings(),
            'photos' => DisplayPhoto::all(),
        ]);
    }

    public function techSupport(): void
    {
        if (!$this->authorizeHelp()) {
            return;
        }

        $isSuperAdmin = ($_SESSION['role'] ?? '') === 'System Admin';

        View::render('tech-support', [
            'title' => 'Tech Support',
            'alert' => $this->pullFlash(),
            'categories' => SupportTicket::CATEGORIES,
            'tickets' => $isSuperAdmin
                ? SupportTicket::allForAdmin()
                : SupportTicket::forReporter((int) $_SESSION['user_id']),
            'isSuperAdmin' => $isSuperAdmin,
        ]);
    }

    public function archivedTechSupport(): void
    {
        if (($_SESSION['role'] ?? '') !== 'System Admin') {
            $this->redirect('?page=tech-support');
            return;
        }

        View::render('tech-support-archive', [
            'title' => 'Archived Tech Support',
            'alert' => $this->pullFlash(),
            'tickets' => SupportTicket::archivedForAdmin(),
        ]);
    }

    /** Read-only endpoint used for immediate duplicate warnings while encoding. */
    public function duplicateCheck(array $query): void
    {
        header('Content-Type: application/json');
        if (empty($_SESSION['user_id'])) {
            http_response_code(401);
            echo json_encode(['exists' => false]);
            return;
        }

        $field = (string) ($query['field'] ?? '');
        $value = $this->clean($query['value'] ?? '');
        $excludeId = (int) ($query['exclude_id'] ?? 0);
        if ($field === 'farmer_group_name') {
            $classification = ($query['classification'] ?? 'organizations') === 'indigenous'
                ? FarmerOrganization::CLASSIFICATION_INDIGENOUS
                : FarmerOrganization::CLASSIFICATION_ORGANIZATION;
            $matches = FarmerOrganization::likelyDuplicates($value, $classification, $excludeId);
            echo json_encode(['exists' => $matches !== [], 'matches' => $matches]);
            return;
        }
        if ($field === 'farmer_possible_duplicate') {
            $matches = Farmer::possibleDuplicates(
                $this->clean($query['first_name'] ?? ''),
                $this->clean($query['middle_name'] ?? ''),
                $this->clean($query['last_name'] ?? ''),
                $this->clean($query['rsbsa'] ?? $query['value'] ?? ''),
                $excludeId
            );
            $enteredRsbsa = Farmer::extractRsbsa($this->clean($query['rsbsa'] ?? $query['value'] ?? ''));
            $hasExactRsbsa = $enteredRsbsa !== '' && array_filter($matches, static fn (array $match): bool => ($match['rsbsa'] ?? '') === $enteredRsbsa) !== [];
            echo json_encode(['exists' => $matches !== [], 'matches' => $matches, 'has_exact_rsbsa' => $hasExactRsbsa]);
            return;
        }
        if ($field === 'transaction_possible_duplicate') {
            $matches = Transaction::possibleIndividualDuplicates(
                $this->clean($query['rsbsa'] ?? $query['value'] ?? ''),
                $this->clean($query['delivery_date'] ?? ''),
                $excludeId
            );
            echo json_encode(['exists' => $matches !== [], 'matches' => $matches, 'has_exact_rsbsa' => false]);
            return;
        }

        $exists = match ($field) {
            'rsbsa' => Farmer::duplicateIdentifierExists($field, $value, $excludeId),
            'wsr' => Transaction::duplicateWsrExists($value, $excludeId),
            default => false,
        };
        echo json_encode(['exists' => $exists]);
    }

    public function userManual(): void
    {
        if (!$this->authorizeHelp()) {
            return;
        }

        View::render('user-manual', [
            'title' => ($_SESSION['role'] ?? '') === 'System Admin' ? 'System Administrator Manual' : "User's Manual",
            'alert' => $this->pullFlash(),
        ]);
    }

    public function applicationInstaller(): void
    {
        if (!$this->authorizeHelp()) {
            return;
        }

        View::render('application-installer', [
            'title' => 'FSR Application Installer',
            'alert' => $this->pullFlash(),
        ]);
    }

    public function storeSupportTicket(array $payload, array $files): void
    {
        if (!$this->authorizeHelp()) {
            return;
        }

        if (($_SESSION['role'] ?? '') === 'System Admin') {
            $this->flash('danger', 'System Admin accounts manage tickets instead of submitting them.');
            $this->redirect('?page=tech-support');
            return;
        }

        $title = $this->clean($payload['title'] ?? '');
        $category = $this->clean($payload['category'] ?? '');
        $description = trim(strip_tags((string) ($payload['description'] ?? ''), '<br>'));

        if ($title === '' || $description === '' || !in_array($category, SupportTicket::CATEGORIES, true)) {
            $this->flash('danger', 'Please complete the ticket title, category, and description.');
            $this->redirect('?page=tech-support');
            return;
        }

        $ticketId = SupportTicket::create([
            'reporter_id' => (int) $_SESSION['user_id'],
            'title' => $title,
            'category' => $category,
            'description' => $description,
            'screenshot_path' => $this->saveSupportScreenshot($files['screenshot'] ?? null),
        ]);

        foreach (SupportTicket::superAdminIds() as $adminId) {
            Notification::add('New tech support ticket submitted: ' . $title . '.', $adminId, 'index.php?page=tech-support', 'tech_support');
        }

        Activity::add($_SESSION['user'] . ' submitted support ticket #' . $ticketId . '.');
        $this->flash('success', 'Support ticket submitted to the developer team.');
        $this->redirect('?page=tech-support');
    }

    /** Receives a browser-captured failure. This endpoint intentionally permits anonymous reports. */
    public function storeErrorReport(array $payload): void
    {
        header('Content-Type: application/json');

        $description = trim((string) ($payload['description'] ?? ''));
        $reportId = strtoupper(trim((string) ($payload['report_id'] ?? '')));
        $pageUrl = trim((string) ($payload['page_url'] ?? ''));
        $browser = trim((string) ($payload['browser'] ?? ''));
        if ($description === '') {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'The error description is required.']);
            return;
        }

        if (!preg_match('/^FSR-\d{8}-\d{6}-[A-F0-9]{6}$/', $reportId)) {
            $reportId = system_error_reference();
        }

        $description = truncate_error_details(redact_error_details($description), 54000);
        $context = implode("\n", array_filter([
            'Report received at: ' . date(DATE_ATOM),
            'Reported page: ' . mb_substr(redact_error_details(strip_tags($pageUrl)), 0, 1000),
            'Reported browser: ' . mb_substr(redact_error_details(strip_tags($browser)), 0, 1000),
            'Reporter session: ' . (!empty($_SESSION['user_id'])
                ? '#' . (int) $_SESSION['user_id'] . ' - ' . ($_SESSION['user'] ?? 'Unknown name') . ' (' . ($_SESSION['role'] ?? 'Unknown role') . ')'
                : 'Anonymous'),
        ], static fn (string $value): bool => trim($value) !== ''));
        $ticketId = SupportTicket::create([
            'reporter_id' => !empty($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null,
            'title' => 'Automatic error report - ' . $reportId,
            'category' => 'System Error',
            'description' => truncate_error_details($description . ($context !== '' ? "\n\nSubmission context:\n" . $context : ''), 64000),
            'screenshot_path' => null,
        ]);

        foreach (SupportTicket::superAdminIds() as $adminId) {
            Notification::add('New automatic error report #' . $ticketId . ' submitted.', $adminId, 'index.php?page=tech-support', 'tech_support');
        }

        if (!empty($_SESSION['user'])) {
            Activity::add($_SESSION['user'] . ' submitted automatic error report #' . $ticketId . '.');
        }

        echo json_encode(['success' => true, 'ticket_id' => $ticketId, 'report_id' => $reportId]);
    }

    public function replySupportTicket(array $payload): void
    {
        if (!$this->authorizeHelp()) {
            return;
        }

        $ticketId = (int) ($payload['ticket_id'] ?? 0);
        $message = $this->clean($payload['message'] ?? '');
        $ticket = SupportTicket::findVisibleTo($ticketId, (int) $_SESSION['user_id'], (string) $_SESSION['role']);

        if (!$ticket || $message === '') {
            $this->flash('danger', 'Please choose a valid ticket and enter a reply.');
            $this->redirect('?page=tech-support');
            return;
        }

        if (($ticket['status'] ?? '') === 'Completed') {
            $this->flash('danger', 'This support ticket is already completed and closed for replies.');
            $this->redirect('?page=tech-support');
            return;
        }

        SupportTicket::addMessage($ticketId, (int) $_SESSION['user_id'], $message);

        if (($_SESSION['role'] ?? '') === 'System Admin') {
            if (!empty($ticket['reporter_id'])) {
                Notification::add('Developer team replied to your ticket: ' . $ticket['title'] . '.', (int) $ticket['reporter_id'], 'index.php?page=tech-support', 'tech_support');
            }
        } else {
            foreach (SupportTicket::superAdminIds() as $adminId) {
                Notification::add('User replied to tech support ticket: ' . $ticket['title'] . '.', $adminId, 'index.php?page=tech-support', 'tech_support');
            }
        }

        Activity::add($_SESSION['user'] . ' replied to support ticket #' . $ticketId . '.');
        $this->flash('success', 'Reply sent.');
        $this->redirect('?page=tech-support');
    }

    public function completeSupportTicket(array $payload): void
    {
        if (($_SESSION['role'] ?? '') !== 'System Admin') {
            $this->flash('danger', 'Only System Admin can change ticket status.');
            $this->redirect('?page=tech-support');
            return;
        }

        $ticketId = (int) ($payload['ticket_id'] ?? 0);
        $ticket = SupportTicket::findVisibleTo($ticketId, (int) $_SESSION['user_id'], (string) $_SESSION['role']);
        if (!$ticket) {
            $this->flash('danger', 'Support ticket was not found.');
            $this->redirect('?page=tech-support');
            return;
        }

        $status = (string) ($payload['status'] ?? 'Completed');
        $previous = (string) ($payload['previous_status'] ?? $ticket['status']);
        if ($previous !== $ticket['status'] || !empty($ticket['admin_archived'])) {
            $this->flash('danger', 'Ticket changed. Review the latest status and try again.');
        } elseif ($status === 'Archive') {
            $this->archiveSupportTicket($payload);
            return;
        } elseif (!in_array($status, ['Open', 'Ongoing', 'Completed'], true)) {
            $this->flash('danger', 'Choose a valid status.');
        } elseif ($status === $previous) {
            $this->flash('success', 'Status unchanged.');
        } elseif (SupportTicket::updateStatus([$ticketId], $status, (int) $_SESSION['user_id'], $previous)) {
            if ($status === 'Completed' && !empty($ticket['reporter_id'])) {
                Notification::add('Your tech support ticket has been marked completed: ' . $ticket['title'] . '.', (int) $ticket['reporter_id'], 'index.php?page=tech-support', 'tech_support');
            }
            Activity::add($_SESSION['user'] . ' set support ticket #' . $ticketId . ' to ' . $status . '.');
            $this->flash('success', 'Ticket #' . $ticketId . ' saved as ' . $status . '.');
        } else {
            $this->flash('danger', 'Ticket changed. Please review it again.');
        }
        $this->redirect('?page=tech-support');
    }

    public function archiveSupportTicket(array $payload): void
    {
        if (!$this->authorizeHelp()) {
            return;
        }

        $ticketId = (int) ($payload['ticket_id'] ?? 0);
        $ticket = SupportTicket::findVisibleTo($ticketId, (int) $_SESSION['user_id'], (string) $_SESSION['role']);
        if (!$ticket) {
            $this->flash('danger', 'Support ticket was not found.');
            $this->redirect('?page=tech-support');
            return;
        }

        SupportTicket::archiveFor($ticketId, (string) $_SESSION['role']);
        Activity::add($_SESSION['user'] . ' archived support ticket #' . $ticketId . '.');
        $this->flash('success', 'Support ticket archived.');
        $this->redirect('?page=tech-support');
    }

    public function bulkSupportTickets(array $payload): void
    {
        if (($_SESSION['role'] ?? '') !== 'System Admin') {
            $this->redirect('?page=tech-support');
            return;
        }

        $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($payload['ticket_ids'] ?? [])))));
        $operation = (string) ($payload['bulk_action'] ?? '');
        if ($ids === [] || !in_array($operation, ['ongoing', 'complete', 'archive', 'complete_archive'], true)) {
            $this->flash('danger', 'Select one or more tickets and a bulk action.');
            $this->redirect('?page=tech-support');
            return;
        }

        if ($operation === 'ongoing') {
            $changed = SupportTicket::updateStatus($ids, 'Ongoing', (int) $_SESSION['user_id']);
            $activity = 'marked ongoing';
            $result = 'marked ongoing.';
        } elseif ($operation === 'complete') {
            $changed = SupportTicket::markCompletedBulk($ids, (int) $_SESSION['user_id']);
            $activity = 'completed';
            $result = 'marked completed.';
        } elseif ($operation === 'complete_archive') {
            $changed = SupportTicket::completeAndArchiveBulk($ids, (int) $_SESSION['user_id']);
            $activity = 'completed and archived';
            $result = 'marked completed and archived.';
        } else {
            $changed = SupportTicket::archiveBulkForAdmin($ids);
            $activity = 'archived';
            $result = 'archived.';
        }

        Activity::add($_SESSION['user'] . ' bulk ' . $activity . ' ' . $changed . ' support ticket(s).');
        $this->flash('success', $changed . ' ticket(s) ' . $result);
        $this->redirect('?page=tech-support');
    }

    public function locationLibrary(): void
    {
        if (!$this->authorizeLocationLibrary()) {
            return;
        }

        View::render('location-library', [
            'title' => 'Location Library',
            'alert' => $this->pullFlash(),
            'locations' => Location::libraryRows(),
            'regions' => Location::allRegions(),
            'branches' => Location::allBranches(),
            'provinces' => Location::allProvinces(),
            'locationDeletionImpact' => !empty($_GET['resolve_location_records']) ? ($_SESSION['location_delete_impact'] ?? null) : null,
        ]);
    }

    public function centralOfficeLibrary(): void
    {
        if (!$this->authorizeLocationLibrary()) {
            return;
        }

        View::render('central-office-library', [
            'title' => 'Central Office Directory',
            'alert' => $this->pullFlash(),
            'locations' => CentralOffice::libraryRows(),
            'departments' => CentralOffice::departments(),
            'divisions' => CentralOffice::divisions(),
        ]);
    }

    public function farmerOrganizationLibrary(array $filters = []): void
    {
        if (!$this->authorizeRecords()) {
            return;
        }

        $filters = $this->withUserLocationDefaults($filters);
        $classification = ($filters['classification'] ?? 'organizations') === 'indigenous'
            ? 'indigenous'
            : 'organizations';
        $locationFilters = array_intersect_key($filters, array_flip(['region_id', 'branch_id', 'province_id', 'warehouse_id']));
        $editOrganization = !empty($filters['edit_id']) ? FarmerOrganization::find((int) $filters['edit_id']) : null;
        if ($editOrganization && !empty($editOrganization['deleted_at'])) {
            $editOrganization = null;
        }
        if ($editOrganization && !isset($filters['classification'])) {
            $classification = ($editOrganization['classification_type'] ?? '') === FarmerOrganization::CLASSIFICATION_INDIGENOUS
                ? 'indigenous'
                : 'organizations';
        }
        $isIndigenousTab = $classification === 'indigenous';
        $organizations = array_values(array_filter(
            FarmerOrganization::all($locationFilters + ['include_deleted' => ($_SESSION['role'] ?? '') === 'System Admin']),
            fn (array $organization): bool => ($organization['classification_type'] ?? FarmerOrganization::CLASSIFICATION_ORGANIZATION)
                === ($isIndigenousTab ? FarmerOrganization::CLASSIFICATION_INDIGENOUS : FarmerOrganization::CLASSIFICATION_ORGANIZATION)
        ));

        View::render('farmer-organization-library', [
            'title' => 'Farmer Groups',
            'alert' => $this->pullFlash(),
            'farmerOrganizations' => $organizations,
            'editOrganization' => $editOrganization,
            'activeClassification' => $classification,
            'locationFilters' => $locationFilters,
            'canManageClassifications' => $this->canEncode(),
        ]);
    }

    public function farmerOrganizationView(array $filters): void
    {
        if (!$this->authorizeRecords()) {
            return;
        }

        $id = (int) ($filters['id'] ?? 0);
        $organization = $id > 0 ? FarmerOrganization::find($id) : null;
        if ($organization && !empty($organization['deleted_at']) && ($_SESSION['role'] ?? '') !== 'System Admin') {
            $organization = null;
        }
        $classification = ($organization['classification_type'] ?? '') === FarmerOrganization::CLASSIFICATION_INDIGENOUS
            ? 'indigenous'
            : 'organizations';

        View::render('farmer-organization-view', [
            'title' => 'Farmer Group Members',
            'alert' => $this->pullFlash(),
            'organization' => $organization,
            'members' => $id > 0 ? FarmerOrganization::members($id) : [],
            'activeClassification' => $classification,
            'versions' => $organization ? RecordVersion::forRecord('farmer_organization', $id) : [],
        ]);
    }

    public function storeFarmerOrganization(array $payload): void
    {
        if (!$this->authorizeLocationLibrary()) {
            return;
        }

        $classification = ($payload['classification'] ?? 'organizations') === 'indigenous' ? 'indigenous' : 'organizations';
        $redirectParams = ['page' => 'farmer-organization-library', 'classification' => $classification];
        foreach (['region_id', 'branch_id', 'province_id', 'warehouse_id'] as $key) {
            if (!empty($payload[$key])) {
                $redirectParams[$key] = $payload[$key];
            }
        }
        $redirectUrl = '?' . http_build_query($redirectParams);
        $name = $this->clean($payload['name'] ?? '');
        if ($name === '') {
            $this->flash('danger', 'Farmer organization name is required.');
            $this->redirect($redirectUrl);
            return;
        }

        FarmerOrganization::create(
            $name,
            (int) ($payload['total_members'] ?? 0),
            $this->clean($payload['office_location'] ?? ''),
            $classification === 'indigenous',
            !empty($payload['organization_warehouse_id']) ? (int) $payload['organization_warehouse_id'] : null,
            $this->clean($payload['authorized_representative'] ?? ''),
            ($payload['verified_farm_area'] ?? '') !== '' ? (float) $payload['verified_farm_area'] : null
        );
        $organizationId = FarmerOrganization::idByName($name);
        if ($organizationId) SyncQueue::enqueue('farmer_organization', (string) $organizationId, 'upsert', FarmerOrganization::find($organizationId) ?? []);
        Activity::add('Farmer group added: ' . $name . '.');
        $this->flash('success', 'Farmer group saved.');
        $this->redirect($redirectUrl);
    }

    public function updateFarmerOrganization(array $payload): void
    {
        if (!$this->authorizeLocationLibrary()) {
            return;
        }

        $classification = ($payload['classification'] ?? 'organizations') === 'indigenous' ? 'indigenous' : 'organizations';
        $redirectParams = ['page' => 'farmer-organization-library', 'classification' => $classification];
        foreach (['region_id', 'branch_id', 'province_id', 'warehouse_id'] as $key) {
            if (!empty($payload[$key])) {
                $redirectParams[$key] = $payload[$key];
            }
        }
        $redirectUrl = '?' . http_build_query($redirectParams);
        $name = $this->clean($payload['name'] ?? '');
        if ($name === '') {
            $this->flash('danger', 'Farmer organization name is required.');
            $this->redirect($redirectUrl);
            return;
        }

        FarmerOrganization::update(
            (int) ($payload['id'] ?? 0),
            $name,
            (int) ($payload['total_members'] ?? 0),
            $this->clean($payload['office_location'] ?? ''),
            $classification === 'indigenous',
            !empty($payload['organization_warehouse_id']) ? (int) $payload['organization_warehouse_id'] : null,
            $this->clean($payload['authorized_representative'] ?? ''),
            ($payload['verified_farm_area'] ?? '') !== '' ? (float) $payload['verified_farm_area'] : null
        );
        $organizationId = (int) ($payload['id'] ?? 0);
        if ($organizationId) SyncQueue::enqueue('farmer_organization', (string) $organizationId, 'upsert', FarmerOrganization::find($organizationId) ?? []);
        Activity::add('Farmer group edited: ' . $name . '.');
        $this->flash('success', 'Farmer group updated.');
        $this->redirect($redirectUrl);
    }

    public function deleteFarmerOrganization(array $payload): void
    {
        if (($_SESSION['role'] ?? '') !== 'System Admin') {
            $this->flash('danger', 'Only System Admin can delete farmer groups.');
            $this->redirect('?page=farmer-organization-library');
            return;
        }

        $id = (int) ($payload['id'] ?? 0);
        $organization = $id > 0 ? FarmerOrganization::find($id) : null;
        $classification = ($payload['classification'] ?? 'organizations') === 'indigenous' ? 'indigenous' : 'organizations';
        $redirectParams = ['page' => 'farmer-organization-library', 'classification' => $classification];
        foreach (['region_id', 'branch_id', 'province_id', 'warehouse_id'] as $key) {
            if (!empty($payload[$key])) {
                $redirectParams[$key] = $payload[$key];
            }
        }

        if (!$organization) {
            $this->flash('danger', 'Farmer group was not found.');
            $this->redirect('?' . http_build_query($redirectParams));
            return;
        }

        $affectedTransactions = Transaction::affectedByFarmerOrganization($id);
        if ($affectedTransactions !== [] && empty($payload['confirm_delete_after_review'])) {
            View::render('deletion-impact', [
                'title' => 'Review Affected Transactions',
                'alert' => $this->pullFlash(),
                'recordType' => 'Farmer Group',
                'recordName' => $organization['name'],
                'transactions' => $affectedTransactions,
                'deleteAction' => 'farmer-organization-delete',
                'deleteFields' => array_merge(['id' => $id, 'classification' => $classification], array_filter($payload, fn ($key): bool => in_array($key, ['region_id', 'branch_id', 'province_id', 'warehouse_id'], true), ARRAY_FILTER_USE_KEY)),
                'cancelUrl' => '?' . http_build_query($redirectParams),
            ]);
            return;
        }

        $deleted = FarmerOrganization::softDelete($id);
        if ($deleted) {
            RecordVersion::record('farmer_organization', $id,
                ['record_status' => 'Active', 'linked_transactions_reviewed' => 'No', 'duplicate_validation' => 'Included'],
                ['record_status' => 'Deleted', 'linked_transactions_reviewed' => $affectedTransactions !== [] ? 'Yes' : 'Not applicable', 'duplicate_validation' => 'Excluded from new-record duplicate checks']
            );
        }
        Activity::add('Farmer group marked deleted: ' . $organization['name'] . '.');
        $this->flash($deleted ? 'success' : 'warning', $deleted ? 'Farmer group marked as deleted.' : 'Farmer group was already marked as deleted.');
        $this->redirect('?' . http_build_query($redirectParams));
    }

    public function updateFarmerOrganizationLocation(array $payload): void
    {
        if (!$this->authorizeLocationLibrary()) {
            return;
        }

        $id = (int) ($payload['id'] ?? 0);
        $organization = $id > 0 ? FarmerOrganization::find($id) : null;
        if (!$organization) {
            $this->flash('danger', 'Farmer organization was not found.');
            $this->redirect('?page=farmer-organization-library');
            return;
        }

        FarmerOrganization::update(
            $id,
            $organization['name'],
            (int) ($organization['total_members'] ?? 0),
            $this->clean($payload['office_location'] ?? ''),
            ($organization['classification_type'] ?? '') === FarmerOrganization::CLASSIFICATION_INDIGENOUS,
            !empty($organization['warehouse_id']) ? (int) $organization['warehouse_id'] : null,
            (string) ($organization['authorized_representative'] ?? ''),
            ($organization['verified_farm_area'] ?? '') !== '' ? (float) $organization['verified_farm_area'] : null
        );
        Activity::add('Farmer organization office location edited: ' . $organization['name'] . '.');
        $this->flash('success', 'Office location updated.');
        $this->redirect('?page=farmer-organization-view&id=' . $id);
    }

    public function login(array $payload): void
    {
        $username = $this->clean($payload['username'] ?? '');
        $password = (string) ($payload['password'] ?? '');
        $resetUser = User::findByUsername($username);

        if (
            $resetUser
            && ($resetUser['status'] ?? '') === 'Deleted'
            && password_verify($password, (string) $resetUser['password_hash'])
        ) {
            $this->flash('danger', 'This account no longer exists. Please contact the system administrator if you need assistance.');
            $this->redirect('?show_login=1');
            return;
        }

        if (
            $resetUser
            && ($resetUser['status'] ?? '') === 'Pending'
            && (int) $resetUser['is_active'] !== 1
            && password_verify($password, (string) $resetUser['password_hash'])
        ) {
            $this->flash(
                'warning',
                'Your account is registered but has not been activated yet. Please contact the system administrator to enable account activation.'
            );
            $this->redirect('?show_login=1');
            return;
        }

        if (
            $resetUser
            && (int) $resetUser['is_active'] === 1
            && ($resetUser['role'] ?? '') !== 'System Admin'
            && password_verify($password, (string) $resetUser['password_hash'])
            && SystemSetting::maintenanceModeEnabled()
        ) {
            $this->flash('warning', 'The system is currently under maintenance. Please come back soon.');
            $this->redirect('?show_login=1');
            return;
        }

        $user = User::authenticate($username, $password);

        if (!$user) {
            $this->redirect('?show_login=1&login_error=1');
            return;
        }

        session_regenerate_id(true);
        $_SESSION['authenticated_at'] = $_SESSION['last_activity'] = time();
        $_SESSION['password_fingerprint'] = hash('sha256', $user['password_hash']);
        $_SESSION['database_restore_epoch'] = \App\Models\DatabaseBackup::epoch();
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        $_SESSION['user_id'] = (int) $user['id'];
        $_SESSION['user'] = $user['full_name'];
        $_SESSION['role'] = $user['role'];
        $_SESSION['profile_image'] = $user['profile_image'] ?? '';
        $_SESSION['default_location'] = User::locationLabel(User::find((int) $user['id']) ?: $user);
        $_SESSION['show_notification_cleanup_prompt'] = Notification::countForUser((int) $user['id']) >= 100;
        Activity::add($_SESSION['user'] . ' logged in.');
        $this->flash('success', 'Welcome back, ' . $_SESSION['user'] . '.');
        $this->redirect();
    }

    public function enforceMaintenanceLogout(bool $jsonResponse = false): bool
    {
        if (
            empty($_SESSION['user_id'])
            || ($_SESSION['role'] ?? '') === 'System Admin'
            || !SystemSetting::maintenanceModeEnabled()
        ) {
            return false;
        }

        Activity::add(($_SESSION['user'] ?? 'User') . ' was logged out for system maintenance.');
        $this->clearAuthenticationSession();
        $message = 'The system requires maintenance. You have been logged out. Please come back soon.';
        $this->flash('warning', $message);

        if ($jsonResponse) {
            header('Content-Type: application/json');
            echo json_encode([
                'maintenance' => true,
                'message' => $message,
                'redirect' => 'index.php?show_login=1',
            ]);
        } else {
            $this->redirect('?show_login=1');
        }

        return true;
    }

    public function maintenanceStatus(): void
    {
        header('Content-Type: application/json');
        $maintenance = ($_SESSION['role'] ?? '') !== 'System Admin'
            && SystemSetting::maintenanceModeEnabled();

        if ($maintenance) {
            $this->flash(
                'warning',
                'The system requires maintenance. You have been logged out. Please come back soon.'
            );
        }

        echo json_encode([
            'maintenance' => $maintenance,
            'redirect' => $maintenance ? 'index.php?show_login=1' : null,
        ]);
    }

    public function requestPasswordReset(array $payload): void
    {
        $username = $this->clean($payload['username'] ?? '');
        $user = $username !== '' ? User::findByUsername($username) : null;
        $configured = \App\Support\ResetMailer::config();
        foreach (['host', 'username', 'password', 'from', 'base_url'] as $key) {
            if (empty($configured[$key])) {
                $this->flash('danger', 'Password reset email is temporarily unavailable. Please contact system support.');
                $this->redirect();
                return;
            }
        }
        if ($user && (int) $user['is_active'] === 1 && filter_var($user['email'], FILTER_VALIDATE_EMAIL)) {
            try { User::requestPasswordReset((int) $user['id']); }
            catch (\Throwable $error) { /* Generic response prevents account disclosure. */ }
        }
        $this->flash('success', 'If your account is eligible, a confirmation code and reset link will be sent to your registered email. Check your inbox and spam folder. Please wait at least 60 seconds before requesting another.');
        $this->redirect('?password_reset_check=1');
    }

    public function checkPasswordResetApproval(array $payload): void
    {
        $username = $this->clean($payload['username'] ?? '');
        $user = preg_match('/^\d{6}$/', $username) ? User::findByUsername($username) : null;

        $grant = $user ? User::verifyResetCode((int) $user['id'], (string) ($payload['reset_code'] ?? '')) : '';
        if ($grant === '') {
            unset($_SESSION['password_reset_user_id'], $_SESSION['password_reset_username'], $_SESSION['password_reset_token']);
            $this->flash(
                'danger',
                'The employee number or confirmation code is invalid or expired. Request a new code if needed.'
            );
            $this->redirect('?password_reset_check=1');
            return;
        }

        session_regenerate_id(true);
        $_SESSION['password_reset_token'] = $grant;
        $_SESSION['password_reset_user_id'] = (int) $user['id'];
        $_SESSION['password_reset_username'] = $user['username'];
        $this->redirect('?password_reset=approved');
    }

    public function completePasswordReset(array $payload): void
    {
        $userId = (int) ($_SESSION['password_reset_user_id'] ?? 0);
        $username = $this->clean($payload['username'] ?? '');
        $user = $userId > 0 ? User::find($userId) : null;

        if (
            !$user
            || $username === ''
            || $username !== ($user['username'] ?? '')
            || !User::resetTokenValid($user, (string) ($_SESSION['password_reset_token'] ?? ''))
        ) {
            unset($_SESSION['password_reset_user_id'], $_SESSION['password_reset_username'], $_SESSION['password_reset_token']);
            $this->flash('danger', 'Your password reset session is invalid or expired. Please request a new code.');
            $this->redirect();
            return;
        }

        $password = (string) ($payload['password'] ?? '');
        if (!security_password_valid($password)) {
            $this->flash('danger', 'Use a password of 12 to 72 bytes. Long passphrases and special characters are allowed.');
            $this->redirect('?password_reset=approved');
            return;
        }

        if ($password === '' || $password !== (string) ($payload['password_confirmation'] ?? '')) {
            $this->flash('danger', 'Password confirmation does not match.');
            $this->redirect('?password_reset=approved');
            return;
        }

        if (!User::completePasswordReset($userId, $password, (string) ($_SESSION['password_reset_token'] ?? ''))) {
            $this->clearAuthenticationSession();
            $this->flash('danger', 'The reset code expired or was already used. Request a new code.');
            $this->redirect('?password_reset_check=1');
            return;
        }
        OfflineDevice::revokeForUser($userId);
        $this->clearAuthenticationSession();
        unset($_SESSION['password_reset_user_id'], $_SESSION['password_reset_username'], $_SESSION['password_reset_token']);
        Activity::add('Password reset completed for ' . $user['username'] . '.');
        $this->flash('success', 'You have successfully changed your password.');
        $this->redirect('?show_login=1');
    }

    public function register(array $payload): void
    {
        $fullName = $this->clean($payload['full_name'] ?? '');
        $username = $this->clean($payload['username'] ?? '');
        $designation = $this->clean($payload['designation'] ?? '');
        $email = $this->clean($payload['email'] ?? '');
        $contactNumber = $this->clean($payload['contact_number'] ?? '');
        $password = (string) ($payload['password'] ?? '');
        $passwordConfirmation = (string) ($payload['password_confirmation'] ?? '');
        $officeScope = ($payload['office_scope'] ?? '') === 'central' ? 'central' : 'field';

        if ($fullName === '' || $username === '' || $designation === '' || $email === '' || $contactNumber === '' || $password === '' || $passwordConfirmation === '') {
            $this->flash('danger', 'Full name, username/employee number, designation, email, contact number, and both password fields are required.');
            $this->redirect('?show_register=1');
            return;
        }

        if (!preg_match('/^\d{6}$/', $username)) {
            $this->flash('danger', 'Username must be your six digit employee number using numbers only.');
            $this->redirect('?show_register=1');
            return;
        }

        if (User::findByUsername($username) !== null) {
            $this->rejectDuplicateRegistrationUsername($username);
            return;
        }

        if (!preg_match('/^[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}$/i', $email)) {
            $this->flash('danger', 'Enter a valid email address.');
            $this->redirect('?show_register=1');
            return;
        }

        if (!preg_match('/^09\d{9}$/', $contactNumber)) {
            $this->flash('danger', 'Contact number must be 11 digits, for example 09xxxxxxxxx.');
            $this->redirect('?show_register=1');
            return;
        }

        if (!security_password_valid($password)) {
            $this->flash('danger', 'Use a password of 12 to 72 bytes. Long passphrases and special characters are allowed.');
            $this->redirect('?show_register=1');
            return;
        }

        if ($password !== $passwordConfirmation) {
            $this->flash('danger', 'Password confirmation does not match.');
            $this->redirect('?show_register=1');
            return;
        }

        try {
            User::register([
                'full_name' => $fullName,
                'username' => $username,
                'office_scope' => $officeScope,
                'region_id' => $officeScope === 'central' ? '' : $this->clean($payload['region_id'] ?? ''),
                'branch_id' => $officeScope === 'central' ? '' : $this->clean($payload['branch_id'] ?? ''),
                'province_id' => $officeScope === 'central' ? '' : $this->clean($payload['province_id'] ?? ''),
                'warehouse_id' => $officeScope === 'central' ? '' : $this->clean($payload['warehouse_id'] ?? ''),
                'central_department_id' => $officeScope === 'central' ? $this->clean($payload['central_department_id'] ?? '') : '',
                'central_division_id' => $officeScope === 'central' ? $this->clean($payload['central_division_id'] ?? '') : '',
                'central_unit_id' => $officeScope === 'central' ? $this->clean($payload['central_unit_id'] ?? '') : '',
                'designation' => $designation,
                'password' => $password,
                'email' => $email,
                'contact_number' => $contactNumber,
            ]);
        } catch (\PDOException $exception) {
            if ($exception->getCode() === '23000' && User::findByUsername($username) !== null) {
                $this->rejectDuplicateRegistrationUsername($username);
                return;
            }

            throw $exception;
        }
        Activity::add('New user registration submitted for ' . $username . '.');
        Notification::addUserRegistrationPending();
        $this->flash('success', 'Registration submitted for System Admin activation.');
        $this->redirect();
    }

    public function updateAccount(array $payload, array $files): void
    {
        if (empty($_SESSION['user_id'])) {
            $this->flash('danger', 'Please log in to update your account.');
            $this->redirect('?page=account');
            return;
        }

        if (($payload['password'] ?? '') !== ($payload['password_confirmation'] ?? '')) {
            $this->flash('danger', 'Password confirmation does not match.');
            $this->redirect('?page=account');
            return;
        }

        if (!empty($payload['password'])) {
            $current = User::find((int) $_SESSION['user_id']);
            if (!$current || !password_verify((string) ($payload['current_password'] ?? ''), $current['password_hash'])
                || !security_password_valid((string) $payload['password'])) {
                $this->flash('danger', 'Enter your current password and a new password of 12 to 72 bytes.');
                $this->redirect('?page=account');
                return;
            }
        }
        $profileImage = $this->saveProfileImage($files['profile_image'] ?? null);
        User::updateAccount((int) $_SESSION['user_id'], [
            'full_name' => $this->clean($payload['full_name'] ?? ''),
            'email' => $this->clean($payload['email'] ?? ''),
            'contact_number' => $this->clean($payload['contact_number'] ?? ''),
            'designation' => $this->clean($payload['designation'] ?? ''),
            'region_id' => $this->clean($payload['region_id'] ?? ''),
            'branch_id' => $this->clean($payload['branch_id'] ?? ''),
            'province_id' => $this->clean($payload['province_id'] ?? ''),
            'warehouse_id' => $this->clean($payload['warehouse_id'] ?? ''),
            'password' => (string) ($payload['password'] ?? ''),
            'profile_image' => $profileImage,
            'offline_enabled' => !empty($payload['offline_enabled']),
        ]);

        $_SESSION['user'] = $this->clean($payload['full_name'] ?? $_SESSION['user']);
        if ($profileImage) {
            $_SESSION['profile_image'] = $profileImage;
        }
        $updatedUser = User::find((int) $_SESSION['user_id']);
        if (!empty($payload['password'])) {
            OfflineDevice::revokeForUser((int) $_SESSION['user_id']);
            $_SESSION['password_fingerprint'] = hash('sha256', $updatedUser['password_hash']);
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
            session_regenerate_id(true);
        }
        $_SESSION['default_location'] = $updatedUser ? User::locationLabel($updatedUser) : 'Not set';

        Activity::add($_SESSION['user'] . ' updated account details.');
        $this->flash('success', 'Account updated.');
        $this->redirect('?page=account');
    }

    public function deactivateAccount(array $payload): void
    {
        if (empty($_SESSION['user_id'])) {
            $this->redirect('?show_login=1');
            return;
        }

        $reason = $this->clean($payload['deactivation_reason'] ?? '');
        if ($reason === '') {
            $this->flash('danger', 'Please specify why you want to deactivate your account.');
            $this->redirect('?page=account');
            return;
        }
        if (($_SESSION['role'] ?? '') === 'System Admin' && User::activeSystemAdminCount() <= 1) {
            $this->flash('danger', 'The final active System Admin account cannot be deactivated.');
            $this->redirect('?page=account');
            return;
        }

        $name = (string) ($_SESSION['user'] ?? 'User');
        User::deactivate((int) $_SESSION['user_id'], mb_substr($reason, 0, 2000));
        Activity::add($name . ' deactivated their account. Reason: ' . $reason);
        $this->clearAuthenticationSession();
        $this->flash('info', 'Your account has been deactivated and you have been signed out.');
        $this->redirect('?show_login=1');
    }

    public function submitDisplayPhoto(array $payload, array $files): void
    {
        if (!$this->authorizeAuthenticated()) return;
        $title = $this->clean($payload['title'] ?? '');
        $photographer = $this->clean($payload['photographer_name'] ?? '');
        $location = $this->clean($payload['location'] ?? '');
        $file = $files['display_photo'] ?? null;
        if ($title === '' || $photographer === '' || !$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $this->flash('danger', 'Add a title, photographer name, and a 4K image to submit your photo.');
            $this->redirect('?page=account#display-settings');
            return;
        }
        if (($file['size'] ?? 0) > 30 * 1024 * 1024 || !in_array(mime_content_type($file['tmp_name']), ['image/jpeg', 'image/png', 'image/webp'], true)) {
            $this->flash('danger', 'Upload a JPG, PNG, or WebP image no larger than 30 MB.');
            $this->redirect('?page=account#display-settings');
            return;
        }
        $size = @getimagesize($file['tmp_name']);
        if (!$size || min((int) $size[0], (int) $size[1]) < 2160 || max((int) $size[0], (int) $size[1]) < 3840) {
            $this->flash('danger', 'Your photo must be 4K: at least 3,840 × 2,160 pixels (or the portrait equivalent).');
            $this->redirect('?page=account#display-settings');
            return;
        }
        $extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        $directory = BASE_PATH . '/assets/uploads/display-submissions';
        if (!is_dir($directory)) mkdir($directory, 0775, true);
        $filename = 'submission-' . $_SESSION['user_id'] . '-' . time() . '-' . bin2hex(random_bytes(4)) . '.' . $extension;
        if (!move_uploaded_file($file['tmp_name'], $directory . '/' . $filename)) {
            $this->flash('danger', 'The photo could not be saved. Please try again.');
            $this->redirect('?page=account#display-settings');
            return;
        }
        DisplayPhoto::create((int) $_SESSION['user_id'], $title, $photographer, $location, 'assets/uploads/display-submissions/' . $filename, (int) $size[0], (int) $size[1]);
        foreach ($this->superAdminIds() as $adminId) Notification::add('New landing photo submission from ' . $_SESSION['user'] . '.', $adminId, 'index.php?page=display-settings');
        Activity::add($_SESSION['user'] . ' submitted a landing page photo for review.');
        $this->flash('success', 'Your 4K photo was submitted for System Admin review.');
        $this->redirect('?page=account#display-settings');
    }

    public function reviewDisplayPhoto(array $payload): void
    {
        if (($_SESSION['role'] ?? '') !== 'System Admin') { $this->redirect(); return; }
        $photo = DisplayPhoto::find((int) ($payload['id'] ?? 0));
        $status = in_array($payload['status'] ?? '', ['Approved', 'Rejected'], true) ? $payload['status'] : 'Rejected';
        if (!$photo) { $this->flash('danger', 'Photo submission was not found.'); $this->redirect('?page=display-settings'); return; }
        $optimized = $status === 'Approved' ? $this->optimizeDisplayPhoto($photo) : null;
        if ($status === 'Approved' && !$optimized) { $this->flash('danger', 'The photo could not be optimized.'); $this->redirect('?page=display-settings'); return; }
        DisplayPhoto::review((int) $photo['id'], $status, max(1, (int) ($payload['position'] ?? 999)), $optimized);
        if (!empty($photo['submitted_by'])) Notification::add('Your landing photo submission “' . $photo['title'] . '” was ' . strtolower($status) . '.', (int) $photo['submitted_by'], 'index.php?page=account#display-settings');
        $this->flash('success', 'Photo ' . strtolower($status) . '.');
        $this->redirect('?page=display-settings');
    }

    public function saveDisplaySettings(array $payload): void
    {
        if (($_SESSION['role'] ?? '') !== 'System Admin') { $this->redirect(); return; }
        DisplayPhoto::updateSettings(min(30, max(3, (int) ($payload['loop_duration'] ?? 7))), !empty($payload['panning_enabled']));
        $this->flash('success', 'Display settings saved.');
        $this->redirect('?page=display-settings');
    }

    public function updateDisplayPhotoPosition(array $payload): void
    {
        if (($_SESSION['role'] ?? '') !== 'System Admin') { $this->redirect(); return; }
        DisplayPhoto::updatePosition((int) ($payload['id'] ?? 0), max(1, (int) ($payload['position'] ?? 999)));
        $this->flash('success', 'Slide position updated.');
        $this->redirect('?page=display-settings');
    }

    public function updateUserAccess(array $payload): void
    {
        if (($_SESSION['role'] ?? '') !== 'System Admin') {
            $this->flash('danger', 'Only System Admin can manage user access.');
            $this->redirect('?page=users');
            return;
        }

        $role = $this->clean($payload['role'] ?? 'Read-Only User');
        $status = $this->clean($payload['status'] ?? 'Pending');
        if (!in_array($role, self::ROLES, true) || !in_array($status, ['Pending', 'Active', 'Disabled', 'Deleted'], true)) {
            $this->flash('danger', 'Select a valid user role and status.');
            $this->redirect('?page=users');
            return;
        }

        $userId = (int) ($payload['user_id'] ?? 0);
        $activeAdminIds = User::activeSystemAdminIds();
        if (
            in_array($userId, $activeAdminIds, true)
            && ($role !== 'System Admin' || $status !== 'Active')
            && count($activeAdminIds) <= 1
        ) {
            $this->flash('danger', 'The final active System Admin account must remain active.');
            $this->redirect('?page=users');
            return;
        }

        User::updateAccess(
            $userId,
            $role,
            $status
        );
        Activity::add('User access updated.');
        $this->flash('success', 'User access updated.');
        $this->redirect('?page=users');
    }

    public function updateMaintenanceMode(array $payload): void
    {
        if (($_SESSION['role'] ?? '') !== 'System Admin') {
            $this->flash('danger', 'Only System Admin can change maintenance mode.');
            $this->redirect();
            return;
        }

        if (!empty($payload['clear_maintenance_schedule'])) {
            SystemSetting::setMaintenanceMode(false);
            SystemSetting::setMaintenanceSchedule(null);
            Activity::add('Scheduled maintenance cancelled.');
            $this->flash('success', 'Scheduled maintenance was cancelled and maintenance mode is OFF.');
            $this->redirect('?page=system-maintenance&tab=maintenance');
            return;
        }

        $enabled = ($payload['maintenance_enabled'] ?? '0') === '1';
        $date = trim((string) ($payload['maintenance_date'] ?? ''));
        $time = trim((string) ($payload['maintenance_time'] ?? ''));
        if (($date === '') !== ($time === '')) {
            $this->flash('danger', 'Set both a maintenance date and time, or leave both blank.');
            $this->redirect('?page=system-maintenance&tab=maintenance');
            return;
        }
        $schedule = null;
        if ($date !== '') {
            $schedule = $date . ' ' . $time . ':00';
            if (strtotime($schedule) === false || strtotime($schedule) <= time()) {
                $this->flash('danger', 'Choose a future date and time for scheduled maintenance.');
                $this->redirect('?page=system-maintenance&tab=maintenance');
                return;
            }
            $enabled = true;
        }
        SystemSetting::setMaintenanceMode($enabled);
        SystemSetting::setMaintenanceSchedule($schedule);
        Activity::add('Maintenance mode ' . ($enabled ? 'enabled.' : 'disabled.'));
        $this->flash('success', $schedule && $enabled ? 'Maintenance is scheduled and users will be notified.' : 'Maintenance mode is now ' . ($enabled ? 'ON.' : 'OFF.'));
        $this->redirect('?page=system-maintenance&tab=maintenance');
    }

    public function updateModuleMaintenance(array $payload): void
    {
        if (($_SESSION['role'] ?? '') !== 'System Admin') {
            $this->flash('danger', 'Only System Admin can change maintenance settings.');
            $this->redirect();
            return;
        }
        $module = (string) ($payload['module'] ?? '');
        if (!in_array($module, ['encoding', 'delivery_schedule'], true)) {
            $this->redirect('?page=system-maintenance&tab=maintenance');
            return;
        }
        $enabled = ($payload['module_enabled'] ?? '0') === '1';
        SystemSetting::setModuleEnabled($module, $enabled);
        Activity::add(ucwords(str_replace('_', ' ', $module)) . ' set to ' . ($enabled ? 'ON.' : 'OFF.'));
        $this->flash('success', ucwords(str_replace('_', ' ', $module)) . ' is now ' . ($enabled ? 'available.' : 'closed for maintenance.'));
        $this->redirect('?page=system-maintenance&tab=maintenance');
    }

    public function updateNoControlNumberTransactionSetting(array $payload): void
    {
        if (($_SESSION['role'] ?? '') !== 'System Admin') {
            $this->flash('danger', 'Only System Admin can change transaction controls.');
            $this->redirect();
            return;
        }

        $allowed = ($payload['allow_no_control_number_transactions'] ?? '0') === '1';
        SystemSetting::setAllowsNoControlNumberTransactions($allowed);
        Activity::add('Transactions from farmers without control numbers set to ' . ($allowed ? 'allowed.' : 'restricted.'));
        $this->flash('success', 'Transactions from farmers without control numbers are now ' . ($allowed ? 'allowed.' : 'restricted.'));
        $this->redirect('?page=system-maintenance&tab=maintenance');
    }

    public function updateAnnualBagLimitSetting(array $payload): void
    {
        if (($_SESSION['role'] ?? '') !== 'System Admin') {
            $this->flash('danger', 'Only System Admin can change transaction controls.');
            $this->redirect();
            return;
        }

        $allowed = ($payload['allow_annual_bag_limit_exceeded'] ?? '0') === '1';
        SystemSetting::setAllowsAnnualBagLimitExceeded($allowed);
        Activity::add('Annual 400-bag transaction limit set to ' . ($allowed ? 'override allowed.' : 'enforced.'));
        $this->flash('success', 'The annual 400-bag limit is now ' . ($allowed ? 'overrideable for encoders.' : 'enforced.'));
        $this->redirect('?page=system-maintenance&tab=maintenance');
    }

    public function updatePossibleDuplicateWarningSetting(array $payload): void
    {
        if (($_SESSION['role'] ?? '') !== 'System Admin') {
            $this->flash('danger', 'Only System Admin can change transaction controls.');
            $this->redirect();
            return;
        }
        $enabled = ($payload['possible_duplicate_warnings'] ?? '0') === '1';
        SystemSetting::setPossibleDuplicateWarningsEnabled($enabled);
        Activity::add('Possible duplicate warnings set to ' . ($enabled ? 'ON.' : 'OFF.'));
        $this->flash('success', 'Possible duplicate warnings are now ' . ($enabled ? 'ON.' : 'OFF.'));
        $this->redirect('?page=system-maintenance&tab=maintenance');
    }

    public function updateUserAccessBulk(array $payload): void
    {
        if (($_SESSION['role'] ?? '') !== 'System Admin') {
            $this->flash('danger', 'Only System Admin can manage user access.');
            $this->redirect('?page=users');
            return;
        }

        $ids = array_map('intval', is_array($payload['user_ids'] ?? null) ? $payload['user_ids'] : []);
        $role = $this->clean($payload['bulk_role'] ?? '') ?: null;
        $status = $this->clean($payload['bulk_status'] ?? '') ?: null;
        if ($ids === []) {
            $this->flash('danger', 'Select at least one user.');
        } elseif (($role !== null && !in_array($role, self::ROLES, true)) || ($status !== null && !in_array($status, ['Pending', 'Active', 'Disabled'], true))) {
            $this->flash('danger', 'Select a valid status or role.');
        } elseif ($role === null && $status === null) {
            $this->flash('danger', 'Choose a status, role, or both to update.');
        } else {
            $activeAdminIds = User::activeSystemAdminIds();
            $removesAdminAccess = ($role !== null && $role !== 'System Admin')
                || ($status !== null && $status !== 'Active');
            if ($removesAdminAccess && array_diff($activeAdminIds, $ids) === []) {
                $this->flash('danger', 'Bulk changes must leave at least one active System Admin account.');
                $this->redirect('?page=users');
                return;
            }
            $updated = User::updateAccessBulk($ids, $role, $status);
            Activity::add('Bulk user access updated for ' . $updated . ' account(s).');
            $this->flash('success', 'User access updated for ' . $updated . ' account(s).');
        }
        $this->redirect('?page=users');
    }

    public function openNotification(array $payload): void
    {
        if (!$this->authorizeAuthenticated()) {
            return;
        }

        $target = Notification::markReadForUser((int) ($payload['notification_id'] ?? 0), (int) $_SESSION['user_id']);
        $this->redirect($target ? substr($target, strlen('index.php')) : '');
    }

    public function clearNotifications(array $payload): void
    {
        if (!$this->authorizeAuthenticated()) {
            return;
        }

        Notification::clearForUser((int) $_SESSION['user_id']);
        $returnTo = (string) ($payload['return_to'] ?? '');

        if ($this->isAjaxRequest()) {
            header('Content-Type: application/json');
            echo json_encode(['success' => true]);
            return;
        }

        if (preg_match('/^\?page=[A-Za-z0-9_\-]+(&[A-Za-z0-9_\-]+=[A-Za-z0-9_\-%.]+)*$/', $returnTo) !== 1) {
            $returnTo = '';
        }

        $this->redirect($returnTo);
    }

    public function deleteAllNotifications(): void
    {
        if (!$this->authorizeAuthenticated()) {
            return;
        }

        Notification::clearForUser((int) $_SESSION['user_id']);
        $this->flash('success', 'All notifications have been permanently deleted.');
        $this->redirect('?page=notifications');
    }

    public function storeLocation(array $payload): void
    {
        if (!$this->authorizeLocationLibrary()) {
            return;
        }

        $type = $this->clean($payload['type'] ?? '');
        $name = $this->clean($payload['name'] ?? '');

        if ($name === '') {
            $this->flash('danger', 'Location name is required.');
            $this->redirect('?page=locations');
            return;
        }

        match ($type) {
            'region' => Location::createRegion($name),
            'branch' => Location::createBranch((int) ($payload['region_id'] ?? 0), $name),
            'province' => Location::createProvince((int) ($payload['branch_id'] ?? 0), $name),
            'warehouse' => Location::createWarehouse((int) ($payload['province_id'] ?? 0), $name),
            default => null,
        };

        Activity::add('Location library updated.');
        $this->flash('success', 'Location added.');
        $this->redirect('?page=locations');
    }

    public function updateLocation(array $payload): void
    {
        if (!$this->authorizeLocationLibrary()) {
            return;
        }

        Location::updateName(
            $this->clean($payload['type'] ?? ''),
            (int) ($payload['id'] ?? 0),
            $this->clean($payload['name'] ?? '')
        );
        Activity::add('Location name edited.');
        $this->flash('success', 'Location updated.');
        $this->redirect('?page=locations');
    }

    public function deleteLocation(array $payload): void
    {
        if (!$this->authorizeLocationLibrary()) {
            return;
        }

        $type = $this->clean($payload['type'] ?? '');
        $id = (int) ($payload['id'] ?? 0);
        if ($impact = Location::deletionImpact($type, $id)) {
            $_SESSION['location_delete_impact'] = ['type' => $type, 'id' => $id, 'records' => $impact];
            $this->redirect('?page=locations&resolve_location_records=1');
            return;
        }

        try {
            Location::delete(
                $type, $id
            );
        } catch (\RuntimeException $exception) {
            $this->flash('danger', $exception->getMessage());
            $this->redirect('?page=locations');
            return;
        }

        Activity::add('Location deleted from library.');
        $this->flash('success', 'Location deleted.');
        $this->redirect('?page=locations');
    }

    public function reassignLocationRecord(array $payload): void
    {
        if (!$this->authorizeLocationLibrary()) return;
        try {
            Location::reassignRecord($this->clean($payload['record_type'] ?? ''), (int) ($payload['record_id'] ?? 0), [
                'region_id' => (int) ($payload['region_id'] ?? 0), 'branch_id' => (int) ($payload['branch_id'] ?? 0),
                'province_id' => (int) ($payload['province_id'] ?? 0), 'warehouse_id' => (int) ($payload['warehouse_id'] ?? 0),
            ]);
            Activity::add('Record location reassigned before location deletion.');
            $this->flash('success', 'Record location updated. Re-open deletion when all affected records have been reassigned.');
        } catch (\Throwable $exception) {
            $report = $this->captureUnexpectedError($exception, 'Reassigning a record location');
            $this->flash('danger', 'The record location could not be updated. Review the error prompt for the exact cause. Reference: ' . $report['reference'] . '.');
        }
        $this->redirect('?page=locations');
    }

    public function storeCentralOfficeLocation(array $payload): void
    {
        if (!$this->authorizeLocationLibrary()) {
            return;
        }

        $type = $this->clean($payload['type'] ?? '');
        $name = $this->clean($payload['name'] ?? '');

        if ($name === '') {
            $this->flash('danger', 'Central office directory name is required.');
            $this->redirect('?page=central-office-directory');
            return;
        }

        match ($type) {
            'department' => CentralOffice::createDepartment($name),
            'division' => CentralOffice::createDivision((int) ($payload['department_id'] ?? 0), $name),
            'unit' => CentralOffice::createUnit((int) ($payload['division_id'] ?? 0), $name),
            default => null,
        };

        Activity::add('Central office directory updated.');
        $this->flash('success', 'Central office directory entry added.');
        $this->redirect('?page=central-office-directory');
    }

    public function updateCentralOfficeLocation(array $payload): void
    {
        if (!$this->authorizeLocationLibrary()) {
            return;
        }

        CentralOffice::updateName(
            $this->clean($payload['type'] ?? ''),
            (int) ($payload['id'] ?? 0),
            $this->clean($payload['name'] ?? '')
        );
        Activity::add('Central office directory name edited.');
        $this->flash('success', 'Central office directory updated.');
        $this->redirect('?page=central-office-directory');
    }

    public function deleteCentralOfficeLocation(array $payload): void
    {
        if (!$this->authorizeLocationLibrary()) {
            return;
        }

        try {
            CentralOffice::delete(
                $this->clean($payload['type'] ?? ''),
                (int) ($payload['id'] ?? 0)
            );
        } catch (\RuntimeException $exception) {
            $this->flash('danger', $exception->getMessage());
            $this->redirect('?page=central-office-directory');
            return;
        }

        Activity::add('Central office directory entry deleted.');
        $this->flash('success', 'Central office directory entry deleted.');
        $this->redirect('?page=central-office-directory');
    }

    public function logout(): void
    {
        Activity::add(($_SESSION['user'] ?? 'User') . ' logged out.');
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
        }
        session_destroy();
        $this->redirect();
    }

    public function storeFarmer(array $payload, array $files): void
    {
        if (!$this->authorizeEncode()) {
            return;
        }

        $genderOrientation = [];
        $genderSelection = $this->clean($payload['gender_orientation'] ?? '');
        if ($genderSelection !== '') {
            $genderOrientation[] = $genderSelection;
        }
        $genderOrientationOther = $this->clean($payload['gender_orientation_other'] ?? '');
        if ($genderOrientationOther !== '' && in_array('Other', $genderOrientation, true)) {
            $genderOrientation[] = $genderOrientationOther;
        }

        $farmer = [
            'rsbsa' => $this->clean($payload['rsbsa'] ?? ''),
            'mao_certification' => $this->clean($payload['mao_certification'] ?? ''),
            'no_available_control_number' => !empty($payload['no_available_control_number']),
            'first_name' => $this->clean($payload['first_name'] ?? ''),
            'middle_name' => $this->clean($payload['middle_name'] ?? ''),
            'last_name' => $this->clean($payload['last_name'] ?? ''),
            'address' => $this->clean($payload['address'] ?? ''),
            'birthdate' => $this->clean($payload['birthdate'] ?? ''),
            'birthplace' => $this->clean($payload['birthplace'] ?? ''),
            'civil_status' => $this->clean($payload['civil_status'] ?? ''),
            'spouse' => $this->clean($payload['spouse'] ?? ''),
            'dependents' => $this->clean($payload['dependents'] ?? ''),
            'contact' => $this->clean($payload['contact'] ?? ''),
            'email' => $this->clean($payload['email'] ?? ''),
            'sex' => $this->clean($payload['sex'] ?? ''),
            'gender_orientation' => $genderOrientation,
            'sector' => $this->arrayValue($payload['sector'] ?? []),
            'is_ip_group_member' => !empty($payload['is_ip_group_member']),
            'farms' => $this->farmEntries($payload),
            'organization' => $this->clean($payload['organization'] ?? ''),
            'province_id' => $this->clean($payload['province_id'] ?? ''),
            'warehouse_id' => $this->clean($payload['warehouse_id'] ?? ''),
            'photo_path' => null,
            'valid_id_path' => null,
            'possible_duplicate_warning' => !empty($payload['possible_duplicate_warning_acknowledged']) ? 'Reviewed and continued despite possible duplicate warning' : '',
        ];

        if ($farmer['is_ip_group_member'] && !in_array('Indigenous People', $farmer['sector'], true)) {
            $farmer['sector'][] = 'Indigenous People';
        }
        if ($farmer['no_available_control_number']) {
            if ($farmer['rsbsa'] !== '' || $farmer['mao_certification'] !== '') {
                $this->flash('danger', 'RSBSA Number and MAO Certification must both be blank when No available control number is selected.');
                $this->redirect('?page=encode-farmer');
                return;
            }
        } elseif ($farmer['rsbsa'] === '' && $farmer['mao_certification'] === '') {
            $this->flash('danger', 'Enter an RSBSA number or MAO Certification, or mark No available control number.');
            $this->redirect('?page=encode-farmer');
            return;
        }

        if ($this->rejectDuplicateFarmerIdentifiers($farmer, 0, '?page=encode-farmer')) {
            return;
        }

        $farmer['photo_path'] = $this->saveFarmerPhoto($files['farmer_photo'] ?? null);
        $farmer['valid_id_path'] = $this->saveFarmerPhoto($files['farmer_valid_id'] ?? null);

        try {
            $farmerId = Farmer::create($farmer);
        } catch (\Throwable $e) {
            $report = $this->captureUnexpectedError($e, 'Saving a farmer profile');
            $this->flash('danger', 'The farmer profile could not be saved. Review the error prompt for the exact cause. Reference: ' . $report['reference'] . '.');
            $this->redirect('?page=encode-farmer');
            return;
        }
        Activity::add('Farmer profile added for ' . $farmer['first_name'] . ' ' . $farmer['last_name'] . '.');
        SyncQueue::enqueue('farmer', (string) $farmerId, 'upsert', Farmer::find($farmerId) ?? $farmer);
        $farmerIdentifier = $farmer['rsbsa'] ?: ($farmer['mao_certification'] ?: trim($farmer['first_name'] . ' ' . $farmer['last_name']));
        Notification::add('New farmer record uploaded: ' . $farmerIdentifier . '.', null, 'index.php?page=farmer-view&id=' . $farmerId, 'farmer_new');
        $this->flash('success', 'Farmer profile saved.');
        $this->redirect('?page=encode-farmer');
    }

    public function updateFarmer(array $payload, array $files): void
    {
        if (!$this->authorizeEncode()) {
            return;
        }

        $id = (int) ($payload['farmer_id'] ?? 0);
        $photoPath = $this->saveFarmerPhoto($files['farmer_photo'] ?? null);
        $validIdPath = $this->saveFarmerPhoto($files['farmer_valid_id'] ?? null);
        $genderOrientation = [];
        $genderSelection = $this->clean($payload['gender_orientation'] ?? '');
        if ($genderSelection !== '') {
            $genderOrientation[] = $genderSelection;
        }
        $genderOrientationOther = $this->clean($payload['gender_orientation_other'] ?? '');
        if ($genderOrientationOther !== '' && in_array('Other', $genderOrientation, true)) {
            $genderOrientation[] = $genderOrientationOther;
        }

        $farmer = [
            'rsbsa' => $this->clean($payload['rsbsa'] ?? ''),
            'mao_certification' => $this->clean($payload['mao_certification'] ?? ''),
            'no_available_control_number' => !empty($payload['no_available_control_number']),
            'first_name' => $this->clean($payload['first_name'] ?? ''),
            'middle_name' => $this->clean($payload['middle_name'] ?? ''),
            'last_name' => $this->clean($payload['last_name'] ?? ''),
            'address' => $this->clean($payload['address'] ?? ''),
            'birthdate' => $this->clean($payload['birthdate'] ?? ''),
            'birthplace' => $this->clean($payload['birthplace'] ?? ''),
            'civil_status' => $this->clean($payload['civil_status'] ?? ''),
            'spouse' => $this->clean($payload['spouse'] ?? ''),
            'dependents' => $this->clean($payload['dependents'] ?? ''),
            'contact' => $this->clean($payload['contact'] ?? ''),
            'email' => $this->clean($payload['email'] ?? ''),
            'sex' => $this->clean($payload['sex'] ?? ''),
            'gender_orientation' => $genderOrientation,
            'sector' => $this->arrayValue($payload['sector'] ?? []),
            'is_ip_group_member' => !empty($payload['is_ip_group_member']),
            'farms' => $this->farmEntries($payload),
            'organization' => $this->clean($payload['organization'] ?? ''),
            'province_id' => $this->clean($payload['province_id'] ?? ''),
            'warehouse_id' => $this->clean($payload['warehouse_id'] ?? ''),
            'possible_duplicate_warning' => !empty($payload['possible_duplicate_warning_acknowledged']) ? 'Reviewed and continued despite possible duplicate warning' : '',
            'photo_path' => $photoPath,
            'valid_id_path' => $validIdPath,
        ];

        if ($farmer['is_ip_group_member'] && !in_array('Indigenous People', $farmer['sector'], true)) {
            $farmer['sector'][] = 'Indigenous People';
        }
        if ($farmer['no_available_control_number']) {
            if ($farmer['rsbsa'] !== '' || $farmer['mao_certification'] !== '') {
                $this->flash('danger', 'RSBSA Number and MAO Certification must both be blank when No available control number is selected.');
                $this->redirect('?page=farmer-view&id=' . $id);
                return;
            }
        } elseif ($farmer['rsbsa'] === '' && $farmer['mao_certification'] === '') {
            $this->flash('danger', 'Enter an RSBSA number or MAO Certification, or mark No available control number.');
            $this->redirect('?page=farmer-view&id=' . $id);
            return;
        }

        if ($this->rejectDuplicateFarmerIdentifiers($farmer, $id, '?page=farmer-view&id=' . $id)) {
            return;
        }

        try {
            Farmer::update($id, $farmer);
        } catch (\Throwable $e) {
            $report = $this->captureUnexpectedError($e, 'Updating a farmer profile');
            $this->flash('danger', 'The farmer profile could not be updated. Review the error prompt for the exact cause. Reference: ' . $report['reference'] . '.');
            $this->redirect('?page=farmer-view&id=' . $id);
            return;
        }
        Activity::add('Farmer profile updated for ' . $farmer['first_name'] . ' ' . $farmer['last_name'] . '.');
        SyncQueue::enqueue('farmer', (string) $id, 'upsert', Farmer::find($id) ?? $farmer);
        $this->flash('success', 'Farmer profile updated.');
        $this->redirect('?page=farmer-view&id=' . $id);
    }

    public function storeTransaction(array $payload): void
    {
        if (!$this->authorizeEncode()) {
            return;
        }

        $transaction = [
            'type' => $this->clean($payload['type'] ?? ''),
            'procurement' => $this->clean($payload['procurement'] ?? ''),
            'rsbsa' => $this->clean($payload['rsbsa'] ?? ''),
            'fo_name' => $this->clean($payload['fo_name'] ?? ''),
            'representative' => $this->clean($payload['representative'] ?? ''),
            'members' => $this->clean($payload['members'] ?? ''),
            'farm_area' => $this->clean($payload['farm_area'] ?? ''),
            'delivery_date' => $this->clean($payload['delivery_date'] ?? ''),
            'wsr' => $this->clean($payload['wsr'] ?? ''),
            'palay_variety' => $this->clean($payload['palay_variety'] ?? 'PD1'),
            'price' => $this->clean($payload['price'] ?? ''),
            'net_kg' => $this->clean($payload['net_kg'] ?? ''),
            'total_amount' => $this->clean($payload['total_amount'] ?? ''),
            'bags' => $this->clean($payload['bags'] ?? ''),
            'warehouse_id' => $this->clean($payload['warehouse_id'] ?? ''),
            'delivered_farmer_ids' => array_map('intval', (array) ($payload['delivered_farmer_ids'] ?? [])),
            'client_control_number' => $this->clean($payload['client_control_number'] ?? ''),
            'confirm_individual_fo_delivery' => !empty($payload['confirm_individual_fo_delivery']),
            'possible_duplicate_warning' => !empty($payload['possible_duplicate_warning_acknowledged']) ? 'Reviewed and continued despite possible duplicate warning' : '',
        ];

        try {
            $transactionResult = Transaction::create($transaction);
        } catch (\DomainException $exception) {
            $_SESSION['transaction_retry'] = ['type' => $transaction['type'], 'transaction_id' => 0, 'values' => $transaction + array_intersect_key($payload, array_flip(['region_id', 'branch_id', 'province_id']))];
            $this->flash('danger', $exception->getMessage());
            $this->redirect(($transaction['type'] === 'Farmer Organization') ? '?page=organization-delivery' : '?page=individual-delivery');
            return;
        } catch (\Throwable $exception) {
            $report = $this->captureUnexpectedError($exception, 'Recording a transaction');
            $this->flash('danger', 'The transaction could not be recorded. Review the error prompt for the exact cause. Reference: ' . $report['reference'] . '.');
            $this->redirect(($transaction['type'] === 'Farmer Organization') ? '?page=organization-delivery' : '?page=individual-delivery');
            return;
        }

        Activity::add('Warehouse transaction recorded for ' . ($transaction['rsbsa'] ?: $transaction['fo_name']) . '.');
        SyncQueue::enqueue('transaction', (string) $transactionResult['transaction_id'], 'upsert', $transaction + ['local_id' => (int) $transactionResult['transaction_id']]);
        Notification::add('New palay delivery awaiting manager review.', null, 'index.php?page=transactions&transaction_id=' . (int) $transactionResult['transaction_id'], $transaction['type'] === 'Farmer Organization' ? 'farmer_delivery_fo' : 'farmer_delivery_individual');
        $flashMessage = 'Transaction recorded.';
        if (!empty($transactionResult['reached_annual_limit'])) {
            $deliveryYear = (int) ($transactionResult['delivery_year'] ?? date('Y'));
            $limitMessage = sprintf(
                'Farmer %s has reached the annual %d-bag delivery limit for %d.',
                $transaction['rsbsa'],
                Transaction::MAX_INDIVIDUAL_ANNUAL_BAGS,
                $deliveryYear
            );
            Notification::add(
                $limitMessage,
                !empty($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null,
                'index.php?page=transactions&q=' . rawurlencode($transaction['rsbsa']) . '&region_id=',
                'annual_bag_limit'
            );
            $flashMessage .= ' ' . $limitMessage;
        }
        $this->notifyCrossLocationPalaySale($transaction);
        $this->flash('success', $flashMessage);
        $this->redirect(($transaction['type'] === 'Farmer Organization') ? '?page=organization-delivery' : '?page=individual-delivery');
    }

    /** Accepts a queued browser delivery. The database unique control number makes retries idempotent. */
    public function syncOfflineTransaction(array $payload): void
    {
        header('Content-Type: application/json');
        if (!$this->authorizeEncode()) { http_response_code(403); echo json_encode(['success' => false, 'message' => 'Your account is not permitted to upload delivery inputs.']); return; }
        $payload['action'] = 'transaction';
        $transaction = [
            'type' => $this->clean($payload['type'] ?? ''), 'procurement' => $this->clean($payload['procurement'] ?? ''),
            'rsbsa' => $this->clean($payload['rsbsa'] ?? ''), 'fo_name' => $this->clean($payload['fo_name'] ?? ''),
            'representative' => $this->clean($payload['representative'] ?? ''), 'members' => $this->clean($payload['members'] ?? ''),
            'farm_area' => $this->clean($payload['farm_area'] ?? ''), 'delivery_date' => $this->clean($payload['delivery_date'] ?? ''),
            'wsr' => $this->clean($payload['wsr'] ?? ''), 'price' => $this->clean($payload['price'] ?? ''),
            'palay_variety' => $this->clean($payload['palay_variety'] ?? 'PD1'),
            'net_kg' => $this->clean($payload['net_kg'] ?? ''), 'bags' => $this->clean($payload['bags'] ?? ''),
            'total_amount' => $this->clean($payload['total_amount'] ?? ''),
            'warehouse_id' => $this->clean($payload['warehouse_id'] ?? ''), 'client_control_number' => $this->clean($payload['client_control_number'] ?? ''),
            'delivered_farmer_ids' => array_map('intval', (array) ($payload['delivered_farmer_ids'] ?? [])),
        ];
        if ($transaction['client_control_number'] === '') { http_response_code(422); echo json_encode(['success' => false, 'message' => 'Offline control number is missing.']); return; }
        try { $result = Transaction::create($transaction); Activity::add('Offline delivery uploaded: ' . $transaction['client_control_number'] . '.'); echo json_encode(['success' => true, 'duplicate' => $result['duplicate'] ?? false, 'id' => $result['transaction_id'] ?? null]); }
        catch (\DomainException $e) { http_response_code(422); echo json_encode(['success' => false, 'message' => $e->getMessage()]); }
        catch (\Throwable $e) {
            $report = $this->captureUnexpectedError($e, 'Uploading an offline delivery', false);
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => $report['summary'], 'error_report' => $report]);
        }
    }

    public function updateTransaction(array $payload): void
    {
        if (!$this->authorizeEncode()) return;
        $id = (int) ($payload['transaction_id'] ?? 0);
        $existing = Transaction::find($id);
        if (!$existing) {
            $this->flash('danger', 'Transaction was not found.');
            $this->redirect('?page=transactions');
            return;
        }
        try {
            Transaction::update($id, [
                'procurement' => $this->clean($payload['procurement'] ?? ''), 'representative' => $this->clean($payload['representative'] ?? ''),
                'members' => $this->clean($payload['members'] ?? ''), 'farm_area' => $this->clean($payload['farm_area'] ?? ''),
                'delivery_date' => $this->clean($payload['delivery_date'] ?? ''), 'wsr' => $this->clean($payload['wsr'] ?? ''),
                'palay_variety' => $this->clean($payload['palay_variety'] ?? 'PD1'),
                'price' => $this->clean($payload['price'] ?? ''), 'net_kg' => $this->clean($payload['net_kg'] ?? ''),
                'total_amount' => $this->clean($payload['total_amount'] ?? ''), 'bags' => $this->clean($payload['bags'] ?? ''),
                'warehouse_id' => $this->clean($payload['warehouse_id'] ?? ''),
                'fo_name' => $this->clean($payload['fo_name'] ?? ''),
                'delivered_farmer_ids' => array_map('intval', (array) ($payload['delivered_farmer_ids'] ?? [])),
                'possible_duplicate_warning' => !empty($payload['possible_duplicate_warning_acknowledged']) ? 'Reviewed and continued despite possible duplicate warning' : '',
            ]);
            $this->flash('success', 'Transaction updated.');
        } catch (\DomainException $e) {
            $_SESSION['transaction_retry'] = ['type' => $existing['seller_type'], 'transaction_id' => $id, 'values' => $payload];
            $this->flash('danger', $e->getMessage());
        } catch (\Throwable $e) {
            $report = $this->captureUnexpectedError($e, 'Updating a transaction');
            $this->flash('danger', 'The transaction could not be updated. Review the error prompt for the exact cause. Reference: ' . $report['reference'] . '.');
        }
        $this->redirect('?page=' . (($existing['seller_type'] ?? '') === 'Farmer Organization' ? 'organization-delivery' : 'individual-delivery') . '&transaction_id=' . $id);
    }

    public function deleteFarmer(array $payload): void
    {
        if (($_SESSION['role'] ?? '') !== 'System Admin') { $this->flash('danger', 'Only System Admin can delete farmer profiles.'); $this->redirect('?page=farmers'); return; }
        $farmerId = (int) ($payload['farmer_id'] ?? 0);
        $farmer = $farmerId > 0 ? Farmer::find($farmerId) : null;
        if (!$farmer) { $this->flash('danger', 'Farmer profile was not found.'); $this->redirect('?page=farmers'); return; }
        $affectedTransactions = Transaction::affectedByFarmer($farmerId);
        if ($affectedTransactions !== [] && empty($payload['confirm_delete_after_review'])) {
            View::render('deletion-impact', [
                'title' => 'Review Affected Transactions',
                'alert' => $this->pullFlash(),
                'recordType' => 'Farmer Profile',
                'recordName' => trim(($farmer['first_name'] ?? '') . ' ' . ($farmer['middle_name'] ?? '') . ' ' . ($farmer['last_name'] ?? '')),
                'transactions' => $affectedTransactions,
                'deleteAction' => 'farmer-delete',
                'deleteFields' => ['farmer_id' => $farmerId],
                'cancelUrl' => '?page=farmers',
            ]);
            return;
        }
        $deleted = Farmer::softDelete($farmerId);
        if ($deleted) {
            RecordVersion::record('farmer', $farmerId,
                ['record_status' => 'Active', 'linked_transactions_reviewed' => 'No', 'duplicate_validation' => 'Included'],
                ['record_status' => 'Deleted', 'linked_transactions_reviewed' => $affectedTransactions !== [] ? 'Yes' : 'Not applicable', 'duplicate_validation' => 'Excluded from new-record duplicate checks']
            );
        }
        $this->flash($deleted ? 'success' : 'danger', $deleted ? 'Farmer profile marked as deleted.' : 'Farmer profile was not found or is already deleted.');
        $this->redirect('?page=farmers');
    }

    public function deleteTransaction(array $payload): void
    {
        if (($_SESSION['role'] ?? '') !== 'System Admin') { $this->flash('danger', 'Only System Admin can delete transactions.'); $this->redirect('?page=transactions'); return; }
        $transactionId = (int) ($payload['transaction_id'] ?? 0);
        $deleted = Transaction::softDelete($transactionId);
        if ($deleted) {
            RecordVersion::record('transaction', $transactionId,
                ['record_status' => 'Active', 'duplicate_validation' => 'Included'],
                ['record_status' => 'Deleted', 'duplicate_validation' => 'Excluded from new-record duplicate checks']
            );
        }
        $this->flash($deleted ? 'success' : 'danger', $deleted ? 'Transaction marked as deleted.' : 'Transaction was not found or is already deleted.');
        $this->redirect('?page=transactions');
    }

    public function redirect(string $fragment = ''): void
    {
        header('Location: index.php' . $fragment);
    }

    private function metrics(array $farmers, array $transactions, array $notifications): array
    {
        $farmerCount = count($farmers);
        $femaleCount = count(array_filter($farmers, fn (array $farmer) => ($farmer['sex'] ?? '') === 'Female'));
        $maleCount = count(array_filter($farmers, fn (array $farmer) => ($farmer['sex'] ?? '') === 'Male'));
        $totalKg = array_reduce($transactions, fn (float $sum, array $transaction) => $sum + (float) ($transaction['net_kg'] ?? 0), 0.0);
        $todayKg = array_reduce(
            $transactions,
            fn (float $sum, array $transaction) => ($transaction['delivery_date'] ?? '') === date('Y-m-d') ? $sum + (float) ($transaction['net_kg'] ?? 0) : $sum,
            0.0
        );
        $unreadCount = count(array_filter($notifications, fn (array $notification) => empty($notification['read'])));

        return compact('farmerCount', 'femaleCount', 'maleCount', 'totalKg', 'todayKg', 'unreadCount');
    }

    private function authorizeAuthenticated(string $returnTo = ''): bool
    {
        if ($this->isAuthenticated()) {
            return true;
        }

        $this->flash('danger', 'Please log in with an activated account to continue.');
        $this->redirect($returnTo);
        return false;
    }

    private function authorizeEncode(): bool
    {
        if (!$this->isAuthenticated()) {
            $this->flash('danger', 'Please log in with an activated account to select an activity.');
            $this->redirect();
            return false;
        }

        if ($this->canEncode()) {
            if (($_SESSION['role'] ?? '') !== 'System Admin' && !SystemSetting::moduleEnabled('encoding')) {
                return $this->maintenanceFeatureDenied();
            }
            return true;
        }

        $this->flash('danger', 'Only Warehouse Personnel and System Admins can encode records.');
        $this->redirect($this->isReadOnlyUser() ? '?page=reports' : '');
        return false;
    }

    private function authorizeDeliverySchedule(): bool
    {
        if (!$this->authorizeEncode()) return false;
        if (($_SESSION['role'] ?? '') !== 'System Admin' && !SystemSetting::moduleEnabled('delivery_schedule')) {
            return $this->maintenanceFeatureDenied();
        }
        return true;
    }

    private function maintenanceFeatureDenied(): bool
    {
        $this->flash('warning', 'This section you are trying to access is closed for maintenance. Try again soon.');
        $this->redirect();
        return false;
    }

    private function authorizeRecords(): bool
    {
        if (!$this->isAuthenticated()) {
            $this->flash('danger', 'Please log in with an activated account to view records.');
            $this->redirect();
            return false;
        }

        if (in_array($_SESSION['role'] ?? '', ['Manager', 'Warehouse Personnel', 'System Admin'], true)) {
            return true;
        }

        $this->flash('danger', 'Read-Only Users can only access the Reports page.');
        $this->redirect('?page=reports');
        return false;
    }

    private function withUserLocationDefaults(array $filters): array
    {
        $locationKeys = ['region_id', 'branch_id', 'province_id', 'warehouse_id'];
        foreach ($locationKeys as $key) {
            if (array_key_exists($key, $filters)) {
                return $filters;
            }
        }

        if (empty($_SESSION['user_id'])) {
            return $filters;
        }

        $user = User::find((int) $_SESSION['user_id']);
        if (!$user) {
            return $filters;
        }

        foreach ($locationKeys as $key) {
            if (!empty($user[$key])) {
                $filters[$key] = (string) $user[$key];
            }
        }

        return $filters;
    }

    private function currentUserLocationValues(): array
    {
        if (empty($_SESSION['user_id'])) {
            return [];
        }

        $user = User::find((int) $_SESSION['user_id']);
        if (!$user) {
            return [];
        }

        return [
            'region_id' => $user['region_id'] ?? '',
            'branch_id' => $user['branch_id'] ?? '',
            'province_id' => $user['province_id'] ?? '',
            'warehouse_id' => $user['warehouse_id'] ?? '',
        ];
    }

    private function assignedDeliveryScheduleWarehouseId(): int
    {
        $location = $this->currentUserLocationValues();
        return (int) ($location['warehouse_id'] ?? 0);
    }

    private function canAccessDeliverySchedule(array $schedule): bool
    {
        if (($_SESSION['role'] ?? '') === 'System Admin') return true;
        $assignedWarehouseId = $this->assignedDeliveryScheduleWarehouseId();
        return $assignedWarehouseId > 0
            && (int) ($schedule['warehouse_id'] ?? 0) === $assignedWarehouseId;
    }

    private function transactionLocationValues(?array $transaction): array
    {
        $values = $this->currentUserLocationValues();
        if (!$transaction) return $values;

        foreach (['region_id', 'branch_id', 'province_id', 'warehouse_id'] as $key) {
            $resolvedKey = 'resolved_' . $key;
            if (!empty($transaction[$resolvedKey])) {
                $values[$key] = $transaction[$resolvedKey];
            }
        }

        return $values;
    }

    private function withCurrentYearDateDefaults(array $filters): array
    {
        if (empty($filters['date_from'])) {
            $filters['date_from'] = date('Y-01-01');
        }

        if (empty($filters['date_to'])) {
            $filters['date_to'] = date('Y-m-d');
        }

        return $filters;
    }

    private function notifyCrossLocationPalaySale(array $transaction): void
    {
        if (($transaction['type'] ?? '') !== 'Individual' || ($transaction['rsbsa'] ?? '') === '') {
            return;
        }

        $farmerId = Farmer::idFromRsbsa($transaction['rsbsa']);
        $farmer = $farmerId ? Farmer::find($farmerId) : null;
        $homeWarehouseId = (int) ($farmer['warehouse_id'] ?? 0);
        $soldWarehouseId = (int) ($transaction['warehouse_id'] ?: (Location::defaultWarehouseId() ?? 0));

        if ($homeWarehouseId <= 0 || $soldWarehouseId <= 0 || $homeWarehouseId === $soldWarehouseId) {
            return;
        }

        $locations = Location::libraryRows();
        $regionsByWarehouse = [];
        foreach ($locations as $location) {
            $regionsByWarehouse[(int) $location['warehouse_id']] = (int) $location['region_id'];
        }
        if (($regionsByWarehouse[$homeWarehouseId] ?? 0) <= 0
            || ($regionsByWarehouse[$homeWarehouseId] ?? 0) !== ($regionsByWarehouse[$soldWarehouseId] ?? 0)) {
            return;
        }

        $message = sprintf(
            'Farmer %s has sold %s kgs of Palay to %s.',
            $farmer['rsbsa'] ?? $transaction['rsbsa'],
            number_format((float) ($transaction['net_kg'] ?? 0), 2),
            Location::warehouseLabel($soldWarehouseId)
        );

        foreach (User::activeIdsForWarehouse($homeWarehouseId) as $userId) {
            Notification::add(
                $message,
                $userId,
                'index.php?page=transactions&q=' . rawurlencode((string) ($farmer['rsbsa'] ?? $transaction['rsbsa'])) . '&region_id=',
                'cross_location_delivery'
            );
        }
    }

    private function authorizeLocationLibrary(): bool
    {
        if (!$this->isAuthenticated()) {
            $this->flash('danger', 'Please log in with an activated account to manage locations.');
            $this->redirect();
            return false;
        }

        if ($this->canEncode()) {
            return true;
        }

        $this->flash('danger', 'Only Warehouse Personnel and System Admins can edit the location library.');
        $this->redirect($this->isReadOnlyUser() ? '?page=reports' : '');
        return false;
    }

    private function authorizeHelp(): bool
    {
        if (!$this->authorizeAuthenticated()) {
            return false;
        }

        if (in_array($_SESSION['role'] ?? '', ['Manager', 'Warehouse Personnel', 'System Admin'], true)) {
            return true;
        }

        $this->flash('danger', 'Read-Only User accounts can only access Reports.');
        $this->redirect('?page=reports');
        return false;
    }

    private function authorizeSignatories(): bool
    {
        if (!$this->authorizeAuthenticated()) {
            return false;
        }

        if (!$this->isReadOnlyUser()) {
            return true;
        }

        $this->flash('danger', 'Signatories are not available to Read-Only User accounts.');
        $this->redirect('?page=reports');
        return false;
    }

    private function isAuthenticated(): bool
    {
        return !empty($_SESSION['user_id']) && !empty($_SESSION['role']);
    }

    private function isAjaxRequest(): bool
    {
        return strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'fetch';
    }

    private function isReadOnlyUser(): bool
    {
        return ($_SESSION['role'] ?? '') === 'Read-Only User';
    }

    private function canEncode(): bool
    {
        return in_array($_SESSION['role'] ?? '', ['Warehouse Personnel', 'System Admin'], true);
    }

    private function superAdminIds(): array
    {
        return SupportTicket::superAdminIds();
    }

    private function sexDisaggregationOptions(array $farmers): array
    {
        $options = ['Female', 'Male'];

        foreach ($farmers as $farmer) {
            foreach (($farmer['gender_orientation'] ?? []) as $orientation) {
                if ($orientation !== '' && !in_array($orientation, $options, true)) {
                    $options[] = $orientation;
                }
            }
        }

        return $options;
    }

    private function filterFarmersBySexData(array $farmers, array $filters): array
    {
        if ($filters === []) {
            return $farmers;
        }

        return array_values(array_filter($farmers, function (array $farmer) use ($filters): bool {
            if (in_array(($farmer['sex'] ?? ''), $filters, true)) {
                return true;
            }

            foreach (($farmer['gender_orientation'] ?? []) as $orientation) {
                if (in_array($orientation, $filters, true)) {
                    return true;
                }
            }

            return false;
        }));
    }

    private function flash(string $type, string $message): void
    {
        $_SESSION['flash'] = compact('type', 'message');
    }

    private function pullTransactionRetry(string $type, int $transactionId): ?array
    {
        $retry = $_SESSION['transaction_retry'] ?? null;
        if (!is_array($retry) || ($retry['type'] ?? '') !== $type || (int) ($retry['transaction_id'] ?? -1) !== $transactionId) return null;
        unset($_SESSION['transaction_retry']);
        return is_array($retry['values'] ?? null) ? $retry['values'] : null;
    }

    /** Preserve complete diagnostics for the error modal and automatic support report. */
    private function captureUnexpectedError(\Throwable $error, string $operation, bool $queueForNextPage = true): array
    {
        $reference = system_error_reference();
        $summary = redact_error_details($operation . ' failed: ' . ($error->getMessage() !== '' ? $error->getMessage() : 'No error message was provided.'));
        $description = 'Operation: ' . $operation . "\n" . throwable_error_report($error, $reference);
        $report = [
            'reference' => $reference,
            'summary' => mb_substr($summary, 0, 800),
            'description' => truncate_error_details($description, 54000),
        ];

        error_log(str_replace("\n", ' | ', $report['description']));
        $report['summary'] = $operation . ' could not be completed. Reference: ' . $reference;
        $report['description'] = 'Contact the administrator with error reference: ' . $reference;
        if ($queueForNextPage) {
            $_SESSION['pending_system_error'] = $report;
        }

        return $report;
    }

    private function clearAuthenticationSession(): void
    {
        $_SESSION = [];
        session_regenerate_id(true);
    }

    private function rejectDuplicateRegistrationUsername(string $username): void
    {
        $_SESSION['registration_username_error'] = [
            'username' => $username,
            'message' => 'The username is already used. Please log in using the username and password.',
        ];
        $this->redirect('?show_register=1');
    }

    /** Block duplicate RSBSA/MAO records before any new farmer data is saved. */
    private function rejectDuplicateFarmerIdentifiers(array $farmer, int $excludeId, string $redirect): bool
    {
        foreach (['rsbsa' => 'RSBSA Number'] as $field => $label) {
            $value = trim((string) ($farmer[$field] ?? ''));
            $existing = Farmer::duplicateIdentifierRecord($field, $value, $excludeId);
            if ($existing === null) {
                continue;
            }

            $name = trim(implode(' ', array_filter([
                $existing['first_name'] ?? '', $existing['middle_name'] ?? '', $existing['last_name'] ?? '',
            ])));
            $details = array_filter([
                'Farmer Key: ' . ($existing['farmer_key'] ?: ('#' . $existing['id'])),
                'Name: ' . ($name ?: 'Not recorded'),
                !empty($existing['birthdate']) ? 'Birth date: ' . $existing['birthdate'] : null,
                !empty($existing['address']) ? 'Address: ' . $existing['address'] : null,
            ]);
            $this->flash('danger', 'An existing farmer has the same ' . $label . ' (' . $value . '). No profile was saved. Verify this matching record: ' . implode('; ', $details) . '.');
            $this->redirect($redirect);
            return true;
        }

        return false;
    }

    private function pullFlash(): ?array
    {
        $flash = $_SESSION['flash'] ?? null;
        unset($_SESSION['flash']);

        return $flash;
    }

    private function clean(mixed $value): string
    {
        return trim(strip_tags((string) $value));
    }

    private function arrayValue(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        return array_map(fn (mixed $item): string => $this->clean($item), $value);
    }

    private function farmEntries(array $payload): array
    {
        $farms = [];
        foreach ((array) ($payload['farms'] ?? []) as $farm) {
            if (!is_array($farm)) {
                continue;
            }
            $entry = [
                'landholding' => $this->arrayValue($farm['landholding'] ?? []),
                'irrigated' => $this->clean($farm['irrigated'] ?? ''),
                'palay_location' => $this->clean($farm['palay_location'] ?? ''),
                'harvest_area' => $this->clean($farm['harvest_area'] ?? ''),
                'main_crop_yield' => $this->clean($farm['main_crop_yield'] ?? $farm['average_yield'] ?? ''),
                'summer_crop_yield' => $this->clean($farm['summer_crop_yield'] ?? ''),
                'third_crop_yield' => $this->clean($farm['third_crop_yield'] ?? ''),
            ];
            if (array_filter($entry, static fn (mixed $value): bool => $value !== '' && $value !== [])) {
                $farms[] = $entry;
            }
        }

        return $farms === [] ? [[
            'landholding' => $this->arrayValue($payload['landholding'] ?? []),
            'irrigated' => $this->clean($payload['irrigated'] ?? ''),
            'palay_location' => $this->clean($payload['palay_location'] ?? ''),
            'harvest_area' => $this->clean($payload['harvest_area'] ?? ''),
            'main_crop_yield' => $this->clean($payload['main_crop_yield'] ?? $payload['average_yield'] ?? ''),
            'summer_crop_yield' => $this->clean($payload['summer_crop_yield'] ?? ''),
            'third_crop_yield' => $this->clean($payload['third_crop_yield'] ?? ''),
        ]] : $farms;
    }

    private function saveProfileImage(?array $file): ?string
    {
        if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            return null;
        }

        if (($file['size'] ?? 0) > 8 * 1024 * 1024) {
            return null;
        }

        $extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        if (!in_array($extension, ['jpg', 'jpeg', 'png', 'webp'], true)) {
            return null;
        }

        $mime = mime_content_type($file['tmp_name']);
        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            return null;
        }

        $directory = BASE_PATH . '/assets/uploads';
        if (!is_dir($directory)) {
            mkdir($directory, 0775, true);
        }

        $filename = 'profile-' . ($_SESSION['user_id'] ?? 'guest') . '-' . time() . '.' . $extension;
        $target = $directory . '/' . $filename;

        if (!move_uploaded_file($file['tmp_name'], $target)) {
            return null;
        }

        return 'assets/uploads/' . $filename;
    }

    private function optimizeDisplayPhoto(array $photo): ?string
    {
        if (!extension_loaded('gd')) return (string) $photo['image_path'];
        $source = BASE_PATH . '/' . ltrim((string) $photo['image_path'], '/');
        $info = @getimagesize($source);
        if (!$info) return null;
        $image = match ($info['mime'] ?? '') {
            'image/jpeg' => @imagecreatefromjpeg($source),
            'image/png' => @imagecreatefrompng($source),
            'image/webp' => @imagecreatefromwebp($source),
            default => false,
        };
        if (!$image) return null;
        $width = imagesx($image); $height = imagesy($image);
        $scale = min(1, 2560 / max($width, $height));
        $targetWidth = max(1, (int) round($width * $scale));
        $targetHeight = max(1, (int) round($height * $scale));
        $canvas = imagecreatetruecolor($targetWidth, $targetHeight);
        imagecopyresampled($canvas, $image, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);
        $directory = BASE_PATH . '/assets/uploads/display';
        if (!is_dir($directory)) mkdir($directory, 0775, true);
        $filename = 'display-' . $photo['id'] . '-' . time() . '.webp';
        $saved = imagewebp($canvas, $directory . '/' . $filename, 78);
        imagedestroy($canvas); imagedestroy($image);
        return $saved ? 'assets/uploads/display/' . $filename : null;
    }

    private function saveFarmerPhoto(?array $file): ?string
    {
        if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            return null;
        }

        if (($file['size'] ?? 0) > 50 * 1024 * 1024) {
            return null;
        }

        $extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        if (!in_array($extension, ['jpg', 'jpeg', 'png'], true)) {
            return null;
        }

        $mime = mime_content_type($file['tmp_name']);
        if (!in_array($mime, ['image/jpeg', 'image/png'], true)) {
            return null;
        }

        $directory = BASE_PATH . '/assets/uploads/farmers';
        if (!is_dir($directory)) {
            mkdir($directory, 0775, true);
        }

        $filename = 'farmer-' . time() . '-' . bin2hex(random_bytes(4)) . '.' . $extension;
        $target = $directory . '/' . $filename;

        if (!move_uploaded_file($file['tmp_name'], $target)) {
            return null;
        }

        return 'assets/uploads/farmers/' . $filename;
    }

    private function saveSupportScreenshot(?array $file): ?string
    {
        if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            return null;
        }

        if (($file['size'] ?? 0) > 8 * 1024 * 1024) {
            return null;
        }

        $extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        if (!in_array($extension, ['jpg', 'jpeg', 'png', 'webp'], true)) {
            return null;
        }

        $mime = mime_content_type($file['tmp_name']);
        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            return null;
        }

        $directory = BASE_PATH . '/assets/uploads/support';
        if (!is_dir($directory)) {
            mkdir($directory, 0775, true);
        }

        $filename = 'ticket-' . ($_SESSION['user_id'] ?? 'user') . '-' . time() . '-' . bin2hex(random_bytes(4)) . '.' . $extension;
        $target = $directory . '/' . $filename;

        if (!move_uploaded_file($file['tmp_name'], $target)) {
            return null;
        }

        return 'assets/uploads/support/' . $filename;
    }
}
