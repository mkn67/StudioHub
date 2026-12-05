"use client";

import { useId, useMemo, useRef, useState } from "react";
import { MapPin, X } from "lucide-react";
import { useResource } from "@/services/api/use-resource";
import { backendEnabled } from "@/services/api/client";
import type { LocationAreaOption, LocationsResponse } from "@/services/api/contracts";

function normalizeVietnamese(text: string): string {
  return text
    .normalize("NFD")
    .replace(/[\u0300-\u036f]/g, "")
    .replace(/đ/gi, "d")
    .toLowerCase()
    .trim();
}

export function LocationAutocomplete({
  value,
  onChange,
  id,
  name = "district",
  placeholder = "Ví dụ: Quận 3, Thảo Điền, TP. Thủ Đức",
  ariaLabel = "Quận hoặc khu vực",
}: {
  value: string;
  onChange: (nextValue: string) => void;
  id?: string;
  name?: string;
  placeholder?: string;
  ariaLabel?: string;
}) {
  const autoId = useId();
  const inputId = id ?? `location-input-${autoId}`;
  const listboxId = `location-listbox-${autoId}`;
  const rootRef = useRef<HTMLDivElement>(null);
  const locations = useResource<LocationsResponse>(backendEnabled ? "/api/locations" : null);

  const [open, setOpen] = useState(false);
  const [activeIndex, setActiveIndex] = useState(-1);

  const options = useMemo<LocationAreaOption[]>(() => {
    const all = locations.data?.items ?? [];
    const query = normalizeVietnamese(value);
    if (!query) return all.slice(0, 10);
    return all
      .filter((item) => {
        const hay = normalizeVietnamese(`${item.district} ${item.city} ${item.label}`);
        return hay.includes(query);
      })
      .slice(0, 10);
  }, [locations.data, value]);

  const choose = (option: LocationAreaOption) => {
    onChange(option.value);
    setOpen(false);
    setActiveIndex(-1);
  };

  return (
    <div
      ref={rootRef}
      className="location-autocomplete"
      onBlur={(e) => {
        if (!e.currentTarget.contains(e.relatedTarget as Node | null)) {
          setOpen(false);
          setActiveIndex(-1);
        }
      }}
    >
      <div className="location-autocomplete-field">
        <MapPin size={15} className="location-autocomplete-icon" aria-hidden="true" />
        <input
          id={inputId}
          name={name}
          type="text"
          role="combobox"
          aria-label={ariaLabel}
          aria-autocomplete="list"
          aria-expanded={open && options.length > 0}
          aria-controls={open ? listboxId : undefined}
          aria-activedescendant={
            open && activeIndex >= 0 && options[activeIndex]
              ? `${listboxId}-opt-${activeIndex}`
              : undefined
          }
          autoComplete="off"
          placeholder={placeholder}
          value={value}
          onFocus={() => setOpen(true)}
          onChange={(e) => {
            onChange(e.target.value);
            setOpen(true);
            setActiveIndex(-1);
          }}
          onKeyDown={(e) => {
            if (!open && ["ArrowDown", "ArrowUp"].includes(e.key) && options.length > 0) {
              setOpen(true);
              setActiveIndex(0);
              e.preventDefault();
              return;
            }
            if (!open) return;
            if (e.key === "Escape") {
              setOpen(false);
              setActiveIndex(-1);
            } else if (e.key === "ArrowDown") {
              e.preventDefault();
              if (!options.length) return;
              setActiveIndex((prev) => (prev + 1) % options.length);
            } else if (e.key === "ArrowUp") {
              e.preventDefault();
              if (!options.length) return;
              setActiveIndex((prev) => (prev <= 0 ? options.length - 1 : prev - 1));
            } else if (e.key === "Enter" && activeIndex >= 0 && options[activeIndex]) {
              e.preventDefault();
              choose(options[activeIndex]);
            }
          }}
        />
        {value && (
          <button
            type="button"
            className="location-autocomplete-clear"
            aria-label="Xóa khu vực"
            onClick={() => {
              onChange("");
              setOpen(false);
            }}
          >
            <X size={14} />
          </button>
        )}
      </div>
      {open && options.length > 0 && (
        <ul id={listboxId} role="listbox" className="location-autocomplete-list">
          {options.map((item, idx) => (
            <li
              key={item.key}
              id={`${listboxId}-opt-${idx}`}
              role="option"
              aria-selected={idx === activeIndex}
              className={`location-autocomplete-option${idx === activeIndex ? " is-active" : ""}`}
              onMouseDown={(e) => {
                e.preventDefault();
                choose(item);
              }}
            >
              <span>
                <strong>{item.district}</strong>
                {item.city ? <small>{item.city}</small> : null}
              </span>
              <span className="location-autocomplete-count">{item.room_count} phòng</span>
            </li>
          ))}
        </ul>
      )}
    </div>
  );
}
