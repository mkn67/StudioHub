"use client";

import {
  createContext,
  useCallback,
  useContext,
  useEffect,
  useMemo,
  useState,
  type ReactNode,
} from "react";
import { useRouter, usePathname } from "next/navigation";
import { useApiSession } from "@/components/api-session";
import { apiRequest, backendEnabled } from "@/services/api/client";
import type { CustomerFavoritesResponse } from "@/services/api/contracts";

export const MAX_COMPARE_ROOMS = 4;
const COMPARE_STORAGE_KEY = "studiohub.compare.rooms.v1";
const COMPARE_META_STORAGE_KEY = "studiohub.compare.meta.v1";

export type CompareRoomMeta = {
  room_id: number;
  name: string;
  studio?: string;
};

export function normalizeCompareIds(ids: unknown[]): number[] {
  const seen = new Set<number>();
  const clean: number[] = [];
  for (const raw of ids) {
    const id = Number(raw);
    if (!Number.isSafeInteger(id) || id <= 0 || seen.has(id)) continue;
    seen.add(id);
    clean.push(id);
    if (clean.length >= MAX_COMPARE_ROOMS) break;
  }
  return clean;
}

export function toggleCompareId(current: number[], roomId: number): number[] {
  const id = Number(roomId);
  if (!Number.isSafeInteger(id) || id <= 0) return current;
  if (current.includes(id)) {
    return current.filter((item) => item !== id);
  }
  if (current.length >= MAX_COMPARE_ROOMS) {
    return current;
  }
  return [...current, id];
}

type DiscoveryContextValue = {
  favoriteIds: number[];
  favoritesLoading: boolean;
  isFavorite: (roomId: number) => boolean;
  toggleFavorite: (roomId: number) => Promise<void>;
  compareIds: number[];
  compareMeta: Record<number, CompareRoomMeta>;
  isCompared: (roomId: number) => boolean;
  toggleCompare: (roomId: number, meta?: Omit<CompareRoomMeta, "room_id">) => { ok: boolean; reason?: string };
  removeCompare: (roomId: number) => void;
  clearCompare: () => void;
  compareNotice: string;
  clearCompareNotice: () => void;
};

const noopAsync = async () => {};
const fallbackContext: DiscoveryContextValue = {
  favoriteIds: [],
  favoritesLoading: false,
  isFavorite: () => false,
  toggleFavorite: noopAsync,
  compareIds: [],
  compareMeta: {},
  isCompared: () => false,
  toggleCompare: () => ({ ok: false }),
  removeCompare: () => {},
  clearCompare: () => {},
  compareNotice: "",
  clearCompareNotice: () => {},
};

const CustomerDiscoveryContext = createContext<DiscoveryContextValue>(fallbackContext);

export function CustomerDiscoveryProvider({ children }: { children: ReactNode }) {
  const session = useApiSession();
  const router = useRouter();
  const pathname = usePathname();
  const isCustomer = backendEnabled && session.user?.role === "customer";

  const [favoriteIds, setFavoriteIds] = useState<number[]>([]);
  const [favoritesLoading, setFavoritesLoading] = useState(false);
  const [compareIds, setCompareIds] = useState<number[]>([]);
  const [compareMeta, setCompareMeta] = useState<Record<number, CompareRoomMeta>>({});
  const [compareNotice, setCompareNotice] = useState("");
  const [storageLoaded, setStorageLoaded] = useState(false);

  // Restore compare list after mount asynchronously so SSR/CSR match without set-state-in-effect.
  useEffect(() => {
    const timer = window.setTimeout(() => {
      try {
        const raw = window.localStorage.getItem(COMPARE_STORAGE_KEY);
        if (raw) {
          const parsed = JSON.parse(raw);
          if (Array.isArray(parsed)) {
            setCompareIds(normalizeCompareIds(parsed));
          }
        }
        const rawMeta = window.localStorage.getItem(COMPARE_META_STORAGE_KEY);
        if (rawMeta) {
          const parsedMeta = JSON.parse(rawMeta);
          if (parsedMeta && typeof parsedMeta === "object" && !Array.isArray(parsedMeta)) {
            setCompareMeta(parsedMeta as Record<number, CompareRoomMeta>);
          }
        }
      } catch {
        /* Ignore storage restrictions */
      }
      setStorageLoaded(true);
    }, 0);
    return () => window.clearTimeout(timer);
  }, []);

  useEffect(() => {
    if (!storageLoaded) return;
    try {
      window.localStorage.setItem(COMPARE_STORAGE_KEY, JSON.stringify(compareIds));
      window.localStorage.setItem(COMPARE_META_STORAGE_KEY, JSON.stringify(compareMeta));
    } catch {
      /* Ignore storage restrictions */
    }
  }, [compareIds, compareMeta, storageLoaded]);

  useEffect(() => {
    if (!isCustomer) {
      return;
    }
    let active = true;
    void Promise.resolve().then(() => {
      if (!active) return;
      setFavoritesLoading(true);
      return apiRequest<CustomerFavoritesResponse>("/api/customer/favorites")
        .then((res) => {
          if (!active) return;
          setFavoriteIds(res.room_ids ?? res.items.map((item) => item.room_id));
        })
        .catch(() => {
          if (active) setFavoriteIds([]);
        })
        .finally(() => {
          if (active) setFavoritesLoading(false);
        });
    });
    return () => {
      active = false;
    };
  }, [isCustomer, session.user?.user_id]);

  const effectiveFavoriteIds = useMemo(
    () => (isCustomer ? favoriteIds : []),
    [isCustomer, favoriteIds]
  );

  const isFavorite = useCallback((roomId: number) => effectiveFavoriteIds.includes(roomId), [effectiveFavoriteIds]);
  const isCompared = useCallback((roomId: number) => compareIds.includes(roomId), [compareIds]);

  const toggleFavorite = useCallback(
    async (roomId: number) => {
      if (!isCustomer) {
        router.push(`/login?returnTo=${encodeURIComponent(pathname || "/rooms")}`);
        return;
      }
      const currentlySaved = favoriteIds.includes(roomId);
      setFavoriteIds((prev) =>
        currentlySaved ? prev.filter((id) => id !== roomId) : [...prev, roomId]
      );
      try {
        const res = await apiRequest<{ room_ids: number[] }>(
          `/api/customer/favorites/${roomId}`,
          { method: currentlySaved ? "DELETE" : "POST" }
        );
        if (Array.isArray(res.room_ids)) {
          setFavoriteIds(res.room_ids);
        }
      } catch {
        setFavoriteIds((prev) =>
          currentlySaved ? [...prev, roomId] : prev.filter((id) => id !== roomId)
        );
      }
    },
    [favoriteIds, isCustomer, pathname, router]
  );

  const toggleCompare = useCallback(
    (roomId: number, meta?: Omit<CompareRoomMeta, "room_id">) => {
      if (compareIds.includes(roomId)) {
        setCompareIds((prev) => prev.filter((id) => id !== roomId));
        setCompareNotice("");
        return { ok: true };
      }
      if (compareIds.length >= MAX_COMPARE_ROOMS) {
        const msg = `Chỉ so sánh tối đa ${MAX_COMPARE_ROOMS} phòng cùng lúc. Bỏ bớt một phòng để thêm phòng mới.`;
        setCompareNotice(msg);
        return { ok: false, reason: msg };
      }
      setCompareIds((prev) => toggleCompareId(prev, roomId));
      if (meta?.name) {
        setCompareMeta((prev) => ({
          ...prev,
          [roomId]: { room_id: roomId, name: meta.name, studio: meta.studio },
        }));
      }
      setCompareNotice("");
      return { ok: true };
    },
    [compareIds]
  );

  const removeCompare = useCallback((roomId: number) => {
    setCompareIds((prev) => prev.filter((id) => id !== roomId));
    setCompareNotice("");
  }, []);

  const clearCompare = useCallback(() => {
    setCompareIds([]);
    setCompareNotice("");
  }, []);

  const clearCompareNotice = useCallback(() => setCompareNotice(""), []);

  const value = useMemo<DiscoveryContextValue>(
    () => ({
      favoriteIds: effectiveFavoriteIds,
      favoritesLoading,
      isFavorite,
      toggleFavorite,
      compareIds,
      compareMeta,
      isCompared,
      toggleCompare,
      removeCompare,
      clearCompare,
      compareNotice,
      clearCompareNotice,
    }),
    [
      effectiveFavoriteIds,
      favoritesLoading,
      isFavorite,
      toggleFavorite,
      compareIds,
      compareMeta,
      isCompared,
      toggleCompare,
      removeCompare,
      clearCompare,
      compareNotice,
      clearCompareNotice,
    ]
  );

  return (
    <CustomerDiscoveryContext.Provider value={value}>
      {children}
    </CustomerDiscoveryContext.Provider>
  );
}

export function useCustomerDiscovery() {
  return useContext(CustomerDiscoveryContext);
}
