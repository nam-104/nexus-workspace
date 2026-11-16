// What a table column is: shared by BaseTable and by the module pages that declare their columns.
export interface TableColumn {
  key: string
  label: string
  sortable?: boolean
  align?: 'left' | 'center' | 'right'
  // Stays in view while the table scrolls sideways (the first column only; BaseTable also pins the checkbox column).
  sticky?: boolean
  // The cell that names the row (rendered as <th scope="row">).
  rowHeader?: boolean
  // For a column with no visible title, such as the actions column: the label is still read by screen readers.
  hideLabel?: boolean
}
