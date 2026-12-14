export const PERMISSIONS = [
    ['view_dashboard', 'View dashboard'],
    ['enter_readings', 'Add daily readings'],
    ['edit_readings', 'Edit previous readings'],
    ['view_reports', 'View reports'],
    ['manage_company_users', 'Manage company users'],
    ['view_employees', 'View common employees'],
    ['manage_employees', 'Manage common employees'],
    ['view_attendance', 'View common attendance'],
    ['approve_leaves', 'Approve employee leave'],
    ['manage_attendance_settings', 'Manage holidays and attendance settings'],
    ['view_attendance_reports', 'View attendance reports'],
    ['record_employee_attendance', 'Record employee attendance'],
    ['view_stock', 'View common stock'],
    ['manage_stock', 'Manage stock items and quantity'],
    ['issue_stock', 'Give stock to borrowers'],
    ['return_stock', 'Receive returned stock'],
    ['view_expenses', 'View company expenses and balances'],
    ['view_today_bill', 'View Today Bill & 66kV Loss (દૈનિક બિલ અને લોસ)'],
    ['view_documents', 'View company documents (કંપનીના દસ્તાવેજો)'],
    ['upload_documents', 'Upload documents and new versions'],
    ['edit_documents', 'Edit document details and read text again'],
    ['delete_documents', 'Trash, restore and permanently delete documents'],
    ['share_documents', 'Share documents and create expiring links'],
];

export const METERS = [
    ['plant_import', 'Plant Import'],
    ['plant_export', 'Plant Export'],
    ['sub_import', '66kV Sub Import'],
    ['sub_export', '66kV Sub Export'],
];

export const today = () => new Date().toISOString().slice(0, 10);
export const monthStart = () => `${today().slice(0, 7)}-01`;
