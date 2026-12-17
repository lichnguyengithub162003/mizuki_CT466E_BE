<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class TechnicianWorkingHoursRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'confirm_conflicts' => ['sometimes', 'boolean'],
            'intervals' => [$this->exists('exceptions') ? 'sometimes' : 'present', 'array', 'list', 'max:100'],
            'intervals.*' => ['required', 'array:weekday,starts_at,ends_at'],
            'exceptions' => ['sometimes', 'array', 'list', 'max:100'],
            'exceptions.*' => ['required', 'array:date,mode,intervals,reason'],
            'exceptions.*.date' => ['required', 'date_format:Y-m-d', 'distinct'],
            'exceptions.*.mode' => ['required', 'in:unavailable,override'],
            'exceptions.*.reason' => ['nullable', 'string', 'max:500'],
            'exceptions.*.intervals' => ['present', 'array', 'list', 'max:24'],
            'exceptions.*.intervals.*' => ['required', 'array:starts_at,ends_at'],
            'exceptions.*.intervals.*.starts_at' => ['required', 'date_format:H:i'],
            'exceptions.*.intervals.*.ends_at' => ['required', 'date_format:H:i', 'after:exceptions.*.intervals.*.starts_at'],
            'intervals.*.weekday' => ['required', 'integer', 'between:0,6'],
            'intervals.*.starts_at' => ['required', 'date_format:H:i'],
            'intervals.*.ends_at' => ['required', 'date_format:H:i', 'after:intervals.*.starts_at'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            foreach ($this->input('exceptions', []) as $index => $exception) {
                $field = "exceptions.$index.intervals";
                $windows = collect($exception['intervals'])->sortBy('starts_at');
                if ($exception['mode'] === 'override' && $windows->isEmpty()) {
                    $validator->errors()->add($field, 'Lịch riêng theo ngày phải có ít nhất một khoảng giờ.');
                }
                $previousEnd = '';
                foreach ($windows as $window) {
                    if ($previousEnd > $window['starts_at']) {
                        $validator->errors()->add($field, 'Các khoảng giờ ngoại lệ không được chồng lấn.');
                    }
                    $previousEnd = $window['ends_at'];
                }
            }
            $ends = [];
            foreach (collect($this->input('intervals', []))->sortBy(fn ($row) => $row['weekday'].' '.$row['starts_at']) as $row) {
                if (($ends[$row['weekday']] ?? '') > $row['starts_at']) {
                    $validator->errors()->add('intervals', 'Các khoảng giờ làm không được chồng lấn.');
                }
                $ends[$row['weekday']] = $row['ends_at'];
            }
        });
    }
}
