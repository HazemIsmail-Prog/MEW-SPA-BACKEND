<?php

namespace App\Support;

class PermissionCatalog
{
    /**
     * The full permission catalog: every grantable action in the system.
     *
     * @return array<int, array{name: string, label: string, group: string}>
     */
    public static function all(): array
    {
        return [
            // Correspondences
            ['name' => 'correspondences.view', 'label' => 'عرض المراسلات', 'group' => 'المراسلات'],
            ['name' => 'correspondences.viewAll', 'label' => 'عرض كل المراسلات دون قيد المشاريع', 'group' => 'المراسلات'],
            ['name' => 'correspondences.create', 'label' => 'إنشاء مراسلة', 'group' => 'المراسلات'],
            ['name' => 'correspondences.update', 'label' => 'تعديل مراسلة', 'group' => 'المراسلات'],
            ['name' => 'correspondences.delete', 'label' => 'حذف مراسلة', 'group' => 'المراسلات'],
            ['name' => 'correspondences.assign-parent', 'label' => 'تعيين أو إلغاء المراسلة الأب', 'group' => 'المراسلات'],
            ['name' => 'correspondences.duplicate', 'label' => 'نسخ مراسلة', 'group' => 'المراسلات'],
            ['name' => 'correspondences.steps.view', 'label' => 'عرض إجراءات المتابعة', 'group' => 'المراسلات'],
            ['name' => 'correspondences.steps.create', 'label' => 'إضافة إجراء متابعة', 'group' => 'المراسلات'],
            ['name' => 'correspondences.steps.update', 'label' => 'تعديل إجراء متابعة أو تبديل إكماله', 'group' => 'المراسلات'],
            ['name' => 'correspondences.steps.delete', 'label' => 'حذف إجراء متابعة', 'group' => 'المراسلات'],
            ['name' => 'correspondences.attachments.view', 'label' => 'عرض المرفقات', 'group' => 'المراسلات'],
            ['name' => 'correspondences.attachments.create', 'label' => 'رفع مرفق', 'group' => 'المراسلات'],
            ['name' => 'correspondences.attachments.update', 'label' => 'تعديل مرفق', 'group' => 'المراسلات'],
            ['name' => 'correspondences.attachments.delete', 'label' => 'حذف مرفق', 'group' => 'المراسلات'],
            ['name' => 'followups.viewAll', 'label' => 'عرض متابعات جميع المستخدمين', 'group' => 'المتابعة'],

            // Letters
            ['name' => 'letters.view', 'label' => 'عرض الكتب الصادرة', 'group' => 'الكتب الصادرة'],
            ['name' => 'letters.viewAll', 'label' => 'عرض كل الكتب الصادرة لا كتبه فقط', 'group' => 'الكتب الصادرة'],
            ['name' => 'letters.create', 'label' => 'إنشاء كتاب صادر', 'group' => 'الكتب الصادرة'],
            ['name' => 'letters.update', 'label' => 'تعديل كتاب صادر', 'group' => 'الكتب الصادرة'],
            ['name' => 'letters.delete', 'label' => 'حذف كتاب صادر', 'group' => 'الكتب الصادرة'],
            ['name' => 'letters.duplicate', 'label' => 'نسخ كتاب صادر', 'group' => 'الكتب الصادرة'],
            ['name' => 'letters.change-author', 'label' => 'تغيير منشئ الكتاب الصادر', 'group' => 'الكتب الصادرة'],

            // Reference data
            ['name' => 'projects.view', 'label' => 'عرض المشاريع', 'group' => 'المشاريع'],
            ['name' => 'projects.create', 'label' => 'إنشاء مشروع', 'group' => 'المشاريع'],
            ['name' => 'projects.update', 'label' => 'تعديل مشروع', 'group' => 'المشاريع'],
            ['name' => 'projects.delete', 'label' => 'حذف مشروع', 'group' => 'المشاريع'],
            ['name' => 'parties.view', 'label' => 'عرض الجهات', 'group' => 'الجهات'],
            ['name' => 'parties.create', 'label' => 'إنشاء جهة', 'group' => 'الجهات'],
            ['name' => 'parties.update', 'label' => 'تعديل جهة', 'group' => 'الجهات'],
            ['name' => 'parties.delete', 'label' => 'حذف جهة', 'group' => 'الجهات'],
            ['name' => 'tags.view', 'label' => 'عرض التصنيفات', 'group' => 'التصنيفات'],
            ['name' => 'tags.create', 'label' => 'إنشاء تصنيف', 'group' => 'التصنيفات'],
            ['name' => 'tags.update', 'label' => 'تعديل تصنيف', 'group' => 'التصنيفات'],
            ['name' => 'tags.delete', 'label' => 'حذف تصنيف', 'group' => 'التصنيفات'],

            // Users & calendar
            ['name' => 'users.view', 'label' => 'عرض المستخدمين', 'group' => 'المستخدمون'],
            ['name' => 'users.create', 'label' => 'إنشاء مستخدم', 'group' => 'المستخدمون'],
            ['name' => 'users.update', 'label' => 'تعديل مستخدم', 'group' => 'المستخدمون'],
            ['name' => 'users.delete', 'label' => 'حذف مستخدم', 'group' => 'المستخدمون'],
            ['name' => 'users.permissions', 'label' => 'منح أو سحب صلاحيات المستخدمين', 'group' => 'المستخدمون'],
            ['name' => 'users.impersonate', 'label' => 'تسجيل الدخول باسم مستخدم آخر', 'group' => 'المستخدمون'],
            ['name' => 'meetings.view', 'label' => 'عرض الاجتماعات', 'group' => 'الاجتماعات'],
            ['name' => 'meetings.create', 'label' => 'إنشاء اجتماع', 'group' => 'الاجتماعات'],
            ['name' => 'meetings.update', 'label' => 'تعديل اجتماع', 'group' => 'الاجتماعات'],
            ['name' => 'meetings.delete', 'label' => 'حذف اجتماع', 'group' => 'الاجتماعات'],
            ['name' => 'vacations.view', 'label' => 'عرض الإجازات', 'group' => 'الإجازات'],
            ['name' => 'vacations.create', 'label' => 'إنشاء إجازة', 'group' => 'الإجازات'],
            ['name' => 'vacations.update', 'label' => 'تعديل إجازة', 'group' => 'الإجازات'],
            ['name' => 'vacations.delete', 'label' => 'حذف إجازة', 'group' => 'الإجازات'],

            // Reports
            ['name' => 'reports.view', 'label' => 'عرض تقارير المشاريع', 'group' => 'التقارير'],
            ['name' => 'infos.view', 'label' => 'عرض معلومات التقارير', 'group' => 'التقارير'],
            ['name' => 'infos.create', 'label' => 'إنشاء معلومة تقرير', 'group' => 'التقارير'],
            ['name' => 'infos.update', 'label' => 'تعديل معلومة تقرير', 'group' => 'التقارير'],
            ['name' => 'infos.delete', 'label' => 'حذف معلومة تقرير', 'group' => 'التقارير'],
            ['name' => 'actions.view', 'label' => 'عرض إجراءات التقارير', 'group' => 'التقارير'],
            ['name' => 'actions.create', 'label' => 'إنشاء إجراء تقرير', 'group' => 'التقارير'],
            ['name' => 'actions.update', 'label' => 'تعديل إجراء تقرير', 'group' => 'التقارير'],
            ['name' => 'actions.delete', 'label' => 'حذف إجراء تقرير', 'group' => 'التقارير'],

            // Snippets
            ['name' => 'snippets.view', 'label' => 'عرض النصوص الجاهزة', 'group' => 'النصوص الجاهزة'],
            ['name' => 'snippets.create', 'label' => 'إنشاء نص جاهز', 'group' => 'النصوص الجاهزة'],
            ['name' => 'snippets.update', 'label' => 'تعديل نص جاهز', 'group' => 'النصوص الجاهزة'],
            ['name' => 'snippets.delete', 'label' => 'حذف نص جاهز', 'group' => 'النصوص الجاهزة'],
            ['name' => 'snippets.global', 'label' => 'جعل النصوص الجاهزة عامة لكل المستخدمين', 'group' => 'النصوص الجاهزة'],

            // System
            ['name' => 'queue.restart', 'label' => 'إعادة تشغيل عامل الطابور', 'group' => 'النظام'],
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function names(): array
    {
        return array_column(self::all(), 'name');
    }

    /**
     * @return array{name: string, label: string, group: string}|null
     */
    public static function find(string $name): ?array
    {
        foreach (self::all() as $permission) {
            if ($permission['name'] === $name) {
                return $permission;
            }
        }

        return null;
    }
}
