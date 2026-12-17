import { describe, expect, it } from 'vitest'
import { changesBody, createBody, emptyForm, formFromEmployee, validateForm, type EmployeeFormValues, type WritableGroups } from '@/modules/employees/employeeForm'
import vi from '@/locales/vi.json'
import { detail } from '../../support/employees'

const ALL: WritableGroups = { salary: true, contract: true, personal_data: true }
const NONE: WritableGroups = { salary: false, contract: false, personal_data: false }
const TODAY = '2026-12-17'
const filled = (overrides: Partial<EmployeeFormValues> = {}): EmployeeFormValues => ({ ...emptyForm(), employee_code: 'E-9', full_name: 'Lê Hoa', email: 'hoa@example.test', ...overrides })

describe('createBody', () => {
  it('sends only the boxes that were filled in, trimmed', () => {
    expect(createBody(filled({ full_name: '  Lê Hoa ', phone: ' ' }), ALL)).toEqual({ employee_code: 'E-9', full_name: 'Lê Hoa', email: 'hoa@example.test' })
  })

  it('sends the salary as a whole number and the currency in capitals, VND when empty', () => {
    const body = createBody(filled({ salary_amount: '15000000', salary_currency: '' }), ALL)
    expect(body.salary).toEqual({ amount: 15000000, currency: 'VND' })
    expect(typeof (body.salary as { amount: unknown }).amount).toBe('number')
    expect(createBody(filled({ salary_amount: '5', salary_currency: 'usd' }), ALL).salary).toEqual({ amount: 5, currency: 'USD' })
  })

  it('sends the contract with a null end date when none is given', () => {
    expect(createBody(filled({ contract_type: 'PERMANENT', contract_start_date: '2025-03-01' }), ALL).contract).toEqual({ type: 'PERMANENT', start_date: '2025-03-01', end_date: null })
  })

  it('never names a confidential group the person may not write, even when its boxes hold text', () => {
    const typed = filled({ salary_amount: '1', contract_type: 'X', contract_start_date: '2025-01-01', national_id: '079201003456', date_of_birth: '1990-01-01', address: 'a', bank_account: 'b' })
    const body = createBody(typed, NONE)
    for (const key of ['salary', 'contract', 'national_id', 'date_of_birth', 'address', 'bank_account']) expect(body).not.toHaveProperty(key)
    expect(createBody(typed, { ...NONE, salary: true })).toHaveProperty('salary')
    expect(createBody(typed, { ...NONE, salary: true })).not.toHaveProperty('contract')
    expect(createBody(typed, { ...NONE, personal_data: true })).toHaveProperty('national_id')
    expect(createBody(typed, { ...NONE, personal_data: true })).not.toHaveProperty('salary')
  })
})

describe('changesBody', () => {
  const initial = formFromEmployee(detail())

  it('is empty when nothing changed, so the Save button can stay locked', () => {
    expect(changesBody(initial, { ...initial }, ALL)).toEqual({})
  })

  it('sends only the boxes that differ', () => {
    expect(changesBody(initial, { ...initial, full_name: 'Nguyễn Văn B', phone: '0900000000' }, ALL)).toEqual({ full_name: 'Nguyễn Văn B', phone: '0900000000' })
  })

  it('does not count a box that only gained spaces as a change', () => {
    expect(changesBody(initial, { ...initial, full_name: ` ${initial.full_name} ` }, ALL)).toEqual({})
  })

  it('clears an optional box with null, and the department and position with null too', () => {
    expect(changesBody(initial, { ...initial, phone: '', department_id: '', position_id: '', address: '' }, ALL)).toEqual({ phone: null, department_id: null, position_id: null, address: null })
  })

  it('sends the whole salary when either of its boxes changed, and null when the amount is cleared', () => {
    expect(changesBody(initial, { ...initial, salary_amount: '20000000' }, ALL)).toEqual({ salary: { amount: 20000000, currency: 'VND' } })
    expect(changesBody(initial, { ...initial, salary_currency: 'usd' }, ALL)).toEqual({ salary: { amount: 15000000, currency: 'USD' } })
    expect(changesBody(initial, { ...initial, salary_amount: '' }, ALL)).toEqual({ salary: null })
  })

  it('sends the whole contract when one of its boxes changed, and null when all are cleared', () => {
    expect(changesBody(initial, { ...initial, contract_end_date: '2027-03-01' }, ALL)).toEqual({ contract: { type: 'PERMANENT', start_date: '2025-03-01', end_date: '2027-03-01' } })
    expect(changesBody(initial, { ...initial, contract_type: '', contract_start_date: '', contract_end_date: '' }, ALL)).toEqual({ contract: null })
  })

  it('never names a group the person may not write, whatever the boxes hold', () => {
    const edited = { ...initial, salary_amount: '1', contract_type: 'X', national_id: '123456789', address: 'elsewhere' }
    expect(changesBody(initial, edited, NONE)).toEqual({})
    expect(changesBody(initial, edited, { ...NONE, contract: true })).toEqual({ contract: { type: 'X', start_date: '2025-03-01', end_date: null } })
  })

  it('leaves a confidential box the person cannot see alone until they type in it', () => {
    const blind = formFromEmployee({ ...detail(), salary: undefined, national_id: undefined })
    expect(blind.salary_amount).toBe('')
    expect(changesBody(blind, { ...blind }, ALL)).toEqual({})
    expect(changesBody(blind, { ...blind, salary_amount: '9' }, ALL)).toEqual({ salary: { amount: 9, currency: 'VND' } })
  })
})

describe('validateForm', () => {
  it('accepts a form with the three required boxes', () => {
    expect(validateForm(filled(), ALL, TODAY)).toEqual({})
  })

  it('asks for the code, the name and the email', () => {
    expect(validateForm(emptyForm(), NONE, TODAY)).toEqual({ employee_code: 'employees.errorRequired', full_name: 'employees.errorRequired', email: 'employees.errorRequired' })
  })

  it.each([
    ['employee_code', '-bad', 'employees.errorCodeInvalid'],
    ['employee_code', 'has space', 'employees.errorCodeInvalid'],
    ['employee_code', 'a'.repeat(51), 'employees.errorCodeInvalid'],
    ['email', 'not-an-email', 'employees.errorEmailInvalid'],
    ['full_name', 'x'.repeat(256), 'employees.errorNameTooLong'],
    ['phone', '9'.repeat(51), 'employees.errorPhoneTooLong'],
  ] as const)('refuses %s "%s"', (field, value, key) => {
    expect(validateForm(filled({ [field]: value }), ALL, TODAY)[field]).toBe(key)
  })

  it.each(['1.5', '-3', 'abc', '1e5'])('refuses the salary amount "%s"', (amount) => {
    expect(validateForm(filled({ salary_amount: amount }), ALL, TODAY).salary_amount).toBe('employees.errorAmountInvalid')
  })

  it('refuses a currency that is not three letters', () => {
    expect(validateForm(filled({ salary_amount: '1', salary_currency: 'DONG' }), ALL, TODAY).salary_currency).toBe('employees.errorCurrencyInvalid')
  })

  it('wants a type and a start date together, and an end date that is not before the start', () => {
    expect(validateForm(filled({ contract_type: 'PERMANENT' }), ALL, TODAY).contract_start_date).toBe('employees.errorRequired')
    expect(validateForm(filled({ contract_start_date: '2025-01-01' }), ALL, TODAY).contract_type).toBe('employees.errorRequired')
    expect(validateForm(filled({ contract_type: 'X', contract_start_date: '2025-02-01', contract_end_date: '2025-01-01' }), ALL, TODAY).contract_end_date).toBe('employees.errorEndBeforeStart')
    expect(validateForm(filled({ contract_type: 'X', contract_start_date: '2025-02-01', contract_end_date: '2025-02-01' }), ALL, TODAY)).toEqual({})
  })

  it('accepts a 9 or 12 digit national id with separators, and refuses other lengths', () => {
    expect(validateForm(filled({ national_id: '079 201.003-456' }), ALL, TODAY).national_id).toBeUndefined()
    expect(validateForm(filled({ national_id: '123456789' }), ALL, TODAY).national_id).toBeUndefined()
    expect(validateForm(filled({ national_id: '12345' }), ALL, TODAY).national_id).toBe('employees.errorNationalIdInvalid')
    expect(validateForm(filled({ national_id: '1234567890123' }), ALL, TODAY).national_id).toBe('employees.errorNationalIdInvalid')
  })

  it('wants a birth date before today', () => {
    expect(validateForm(filled({ date_of_birth: TODAY }), ALL, TODAY).date_of_birth).toBe('employees.errorBirthInFuture')
    expect(validateForm(filled({ date_of_birth: '2030-01-01' }), ALL, TODAY).date_of_birth).toBe('employees.errorBirthInFuture')
    expect(validateForm(filled({ date_of_birth: '1995-04-17' }), ALL, TODAY).date_of_birth).toBeUndefined()
  })

  it('does not check the boxes of a group the person may not write (they are not sent)', () => {
    expect(validateForm(filled({ salary_amount: 'abc', contract_type: 'x', national_id: '1' }), NONE, TODAY)).toEqual({})
  })

  it('says every refusal with a phrase that exists in the Vietnamese texts', () => {
    const bad = filled({
      employee_code: '-',
      full_name: 'x'.repeat(256),
      email: 'x',
      phone: '9'.repeat(51),
      joined_date: 'x',
      salary_amount: 'x',
      salary_currency: 'x',
      contract_type: 'y'.repeat(51),
      contract_start_date: 'x',
      contract_end_date: 'x',
      national_id: '1',
      date_of_birth: 'x',
      address: 'a'.repeat(501),
      bank_account: 'b'.repeat(51),
    })
    const keys = new Set(Object.values(validateForm(bad, ALL, TODAY)))
    keys.add('employees.errorRequired')
    keys.add(validateForm(filled({ contract_type: 'X', contract_start_date: '2025-02-01', contract_end_date: '2025-01-01' }), ALL, TODAY).contract_end_date as string)
    keys.add(validateForm(filled({ date_of_birth: TODAY }), ALL, TODAY).date_of_birth as string)
    expect(keys.size).toBeGreaterThan(10)
    const texts = vi.employees as Record<string, unknown>
    for (const key of keys) expect(texts[key.replace('employees.', '')], key).toEqual(expect.any(String))
  })
})
