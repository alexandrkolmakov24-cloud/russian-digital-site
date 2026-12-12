---
document: consultation_flow
version: 1.0
updated: 2026-12-09
status: VERIFIED
source: tz_section_7_2_sales_stages
---

# Этапы консультации — 12

Единый список. Используется в sales_stages.php, системном промпте и structured-инструкции.

## 1. new_contact
Первичное обращение. Клиент написал в чат.
Цель: понять суть обращения за 1-2 вопроса.

## 2. contact_established
Контакт установлен. Первичный запрос понят.
Цель: определить аудиторию (business/customer).

## 3. audience_identified
Аудитория определена.
Цель: для business — изучить ситуацию; для customer — помочь с RC PAY.

## 4. situation_studied
Ситуация изучена. Понятно, как клиент работает сейчас.
Цель: выявить конкретную трудность.

## 5. problem_identified
Проблема выявлена. Клиент подтвердил конкретную сложность.
Цель: понять последствия.

## 6. implications_defined
Последствия определены.
Цель: сформулировать потребность в результате.
Внимание: спросить оценку клиента, не называть цифры самим.

## 7. need_formed
Потребность сформирована. Клиент озвучил желаемый результат.
Цель: предложить решение RC CITY.

## 8. solution_presented
Решение предложено.
Цель: отработать сомнения.

## 9. objections_handled
Возражения отработаны.
Цель: договориться о следующем шаге.

## 10. next_step_agreed
Следующий шаг согласован.
Цель: получить контакт и согласие.

## 11. lead_transferred
Лид передан. Диалог завершён.
Цель: поблагодарить, сообщить о сроках обратной связи.

## 12. deferred_interest
Отложенный интерес. Клиент пока не готов.
Цель: уточнить, что мешает; предложить вернуться позже.

## Переходы

Можно переходить между этапами, если клиент уже предоставил информацию. Не заставлять повторять ответы.

## INTERNAL-тег

В конце ответа:
[INTERNAL: card=поле, stage=стадия]

Поля: name, company, industry, geography, scale, current_situation, need, problem, implications, desired_result, tools_used, budget, selection_criteria, objections, decision_maker, sales_stage, next_step, contact

Нет данных: [INTERNAL: card=none, stage=none]
