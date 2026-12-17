<?php

namespace App\Http\Requests\Admin;

use Carbon\CarbonImmutable;
use Illuminate\Validation\Validator;

class AppointmentCalendarRequest extends ListAppointmentsRequest
{
    public function rules(): array
    {
        return [...parent::rules(), 'date_from' => ['required', 'date_format:Y-m-d'],
            'date_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:date_from']];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isEmpty() && CarbonImmutable::parse($this->input('date_from'))->diffInDays(CarbonImmutable::parse($this->input('date_to'))) > 61) {
                $validator->errors()->add('date_to', 'Chỉ được tải tối đa 62 ngày mỗi lần.');
            }
        });
    }
}
