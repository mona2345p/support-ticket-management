<?php

namespace App\Http\Requests;

use App\Enums\TicketPriority;
use App\Enums\TicketStatus;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreTicketRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string'],
            'customer_id' => ['required', 'integer', 'exists:customers,id'],
            'department_id' => ['required', 'integer', 'exists:departments,id'],
            'priority' => ['required', Rule::enum(TicketPriority::class)],
            'due_date' => ['required', 'date', 'after_or_equal:today'],
            'status' => ['sometimes', 'nullable', Rule::enum(TicketStatus::class)],
            'assignee_user_id' => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'title.required' => 'Enter a ticket title.',
            'title.string' => 'The ticket title must be text.',
            'title.max' => 'The ticket title must be 255 characters or fewer.',

            'description.required' => 'Enter a ticket description.',
            'description.string' => 'The ticket description must be text.',

            'customer_id.required' => 'Select a customer.',
            'customer_id.integer' => 'The selected customer is invalid.',
            'customer_id.exists' => 'Select an existing customer.',

            'department_id.required' => 'Select a department.',
            'department_id.integer' => 'The selected department is invalid.',
            'department_id.exists' => 'Select an existing department.',

            'priority.required' => 'Select a priority.',
            'priority.enum' => 'Select a valid priority: Low, Medium, High, or Urgent.',

            'due_date.required' => 'Select a due date.',
            'due_date.date' => 'Enter a valid due date.',
            'due_date.after_or_equal' => 'The due date must be today or a future date.',

            'status.string' => 'The selected status is invalid.',
            'status.enum' => 'Select a valid status: New, In Progress, Pending Response, Resolved, or Closed.',

            'assignee_user_id.integer' => 'The selected assignee is invalid.',
            'assignee_user_id.exists' => 'Select an existing assignee.',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'title' => 'ticket title',
            'description' => 'ticket description',
            'customer_id' => 'customer',
            'department_id' => 'department',
            'priority' => 'priority',
            'due_date' => 'due date',
            'status' => 'status',
            'assignee_user_id' => 'assignee',
        ];
    }
}
