param(
    [Parameter(Mandatory = $true)][string]$WorkbookPath,
    [ValidateSet('single', 'multi')][string]$Variant = 'multi'
)

$expected = Join-Path (Get-Location).Path 'storage\framework\testing\product-edit-mysql-e2e.xlsx'
$resolved = (Resolve-Path -LiteralPath $WorkbookPath).Path
if ($resolved -ne $expected) { throw 'Excel test only permits the isolated generated workbook.' }

$excel = New-Object -ComObject Excel.Application
$excel.Visible = $false
$excel.DisplayAlerts = $false
$excel.AutomationSecurity = 3
$book = $null
try {
    $book = $excel.Workbooks.Open($resolved, 0, $false)
    $sheet = $book.Worksheets.Item(1)
    $lastColumn = $sheet.UsedRange.Columns.Count
    $changes = @{ name = 'E2E New Product Name' }
    if ($Variant -eq 'multi') {
        $changes.short_description = 'E2E New Short Description'
        $changes.seo_title = 'E2E New SEO'
        $changes.seo_description = 'E2E New SEO Description'
    }
    foreach ($field in $changes.Keys) {
        $found = $false
        for ($column = 1; $column -le $lastColumn; $column++) {
            if ($sheet.Cells.Item(1, $column).Text -eq $field) {
                $sheet.Cells.Item(2, $column).Value2 = $changes[$field]
                $found = $true
                break
            }
        }
        if (-not $found) { throw "Missing column $field" }
    }
    $book.Save()
} finally {
    if ($null -ne $book) { $book.Close($false) }
    $excel.Quit()
    [void][System.Runtime.InteropServices.Marshal]::FinalReleaseComObject($excel)
}
