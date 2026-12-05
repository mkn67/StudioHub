"use client";

import { ChevronDown, ChevronUp } from "lucide-react";

/**
 * Pure helper strictly for `/rooms` filter numeric steppers where
 * downward action (`direction === "down"`) INCREASES and
 * upward action (`direction === "up"`) DECREASES the value.
 */
export function stepInvertedFilterValue(
  current: number,
  direction: "up" | "down",
  min: number,
  max: number,
  step: number = 1
): number {
  const safeCurrent = Number.isFinite(current) ? current : min;
  const safeStep = step > 0 ? step : 1;
  const rawNext = direction === "down" ? safeCurrent + safeStep : safeCurrent - safeStep;
  return Math.max(min, Math.min(max, rawNext));
}

export function FilterNumberStepper({
  id,
  name,
  label,
  value,
  min = 0,
  max = 10000,
  step = 1,
  placeholder = "0",
  unit,
  onChange,
}: {
  id: string;
  name: string;
  label: string;
  value: number;
  min?: number;
  max?: number;
  step?: number;
  placeholder?: string;
  unit?: string;
  onChange: (nextValue: number) => void;
}) {
  const handleStep = (direction: "up" | "down") => {
    onChange(stepInvertedFilterValue(value, direction, min, max, step));
  };

  return (
    <div className="filter-stepper-field">
      <label htmlFor={id}>
        {label}
        {unit ? ` (${unit})` : ""}
      </label>
      <div className="filter-stepper-box" data-testid={`filter-stepper-${name}`}>
        <input
          id={id}
          name={name}
          type="text"
          inputMode="numeric"
          pattern="[0-9]*"
          aria-label={label}
          placeholder={placeholder}
          value={value > 0 ? String(value) : ""}
          onChange={(e) => {
            const digits = e.target.value.replace(/[^\d]/g, "");
            if (!digits) {
              onChange(min);
              return;
            }
            const parsed = Number(digits);
            if (Number.isFinite(parsed)) {
              onChange(Math.max(min, Math.min(max, parsed)));
            }
          }}
          onKeyDown={(e) => {
            if (e.key === "ArrowDown") {
              e.preventDefault();
              handleStep("down");
            } else if (e.key === "ArrowUp") {
              e.preventDefault();
              handleStep("up");
            }
          }}
        />
        <div className="filter-stepper-controls">
          <button
            type="button"
            className="filter-stepper-btn"
            data-direction="up"
            aria-label={`Giảm ${label}`}
            title="Giảm giá trị"
            onClick={() => handleStep("up")}
            disabled={value <= min}
          >
            <ChevronUp size={14} />
          </button>
          <button
            type="button"
            className="filter-stepper-btn"
            data-direction="down"
            aria-label={`Tăng ${label}`}
            title="Tăng giá trị"
            onClick={() => handleStep("down")}
            disabled={value >= max}
          >
            <ChevronDown size={14} />
          </button>
        </div>
      </div>
    </div>
  );
}
