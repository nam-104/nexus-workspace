// Locale keys of the permission labels. A permission code such as employee.salary.view has dots, which a locale key
// cannot carry (they mean nesting), so the dots become underscores: permissionLabels.employee_salary_view. A test checks
// that every code of the backend catalog has its label.
export const permissionLabelKey = (code: string): string => code.replaceAll('.', '_')

// The group of a permission is the first part of its code (PermissionInfo.module); the same rule for the group names.
export const permissionModuleKey = (module: string): string => module.replaceAll('.', '_')
