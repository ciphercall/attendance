<?php

namespace App\Livewire\Concerns;

use App\Services\Reports\ReportEmployeeOptions;

trait FiltersReportByEmployee
{
    public int $employee_id = 0;

    public string $employee_search = '';

    public string $employee_label = '';

    /** @var list<array{id: int, name: string, pin: int, label: string, designation: string, search: string}> */
    public array $employeeOptions = [];

    /**
     * @param  list<array{id: int, name: string, pin: int, label: string, designation: string, search: string}>|null  $options
     * @param  array{sector_id?: int, department_id?: int, designation_id?: int}|null  $masterData  narrows the combobox to employees of the selected sector/department/designation
     */
    protected function loadEmployeeFilterOptions(?array $options = null, ?array $masterData = null): void
    {
        $this->employeeOptions = $options ?? app(ReportEmployeeOptions::class)->all([], $masterData);

        // The selected employee must stay inside the narrowed list, otherwise the
        // combobox label and the report filter contradict what the list offers.
        if ($this->employee_id > 0 && ! in_array($this->employee_id, array_column($this->employeeOptions, 'id'), true)) {
            $this->clearEmployee();
        }
    }

    /**
     * Load options plus every employee identifier present in the page's dataset,
     * so employees with report rows are always selectable in the filter.
     *
     * @param  list<int>  $extraIds
     * @param  array{sector_id?: int, department_id?: int, designation_id?: int}|null  $masterData
     */
    protected function loadEmployeeFilterOptionsWithIds(array $extraIds, ?array $masterData = null): void
    {
        $this->loadEmployeeFilterOptions(app(ReportEmployeeOptions::class)->all($extraIds, $masterData));
    }

    public function selectEmployee(int $employeeId, string $label): void
    {
        $this->authorizeEmployeeFilter();
        $this->employee_id = $employeeId;
        $this->employee_label = $label;
        $this->employee_search = $label;
    }

    public function clearEmployee(): void
    {
        $this->employee_id = 0;
        $this->employee_label = '';
        $this->employee_search = '';
    }

    abstract protected function authorizeEmployeeFilter(): void;
}
