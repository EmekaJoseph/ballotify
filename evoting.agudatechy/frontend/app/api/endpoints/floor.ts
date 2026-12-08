import api from '../index';
import type { FloorPublicState, FloorState } from '~/types';

type Id = number | string;
const base = (eventId: Id) => `/events/${eventId}/floor`;

/** Running a floor election (organiser). Every call returns the whole meeting state. */
export const floorApi = {
    state: (eventId: Id) => api.get<FloorState>(base(eventId)),
    addRound: (eventId: Id, data: { title: string; vice_title?: string | null }) => api.post<FloorState>(`${base(eventId)}/rounds`, data),
    updateRound: (eventId: Id, roundId: Id, data: { title?: string; vice_title?: string | null }) => api.patch<FloorState>(`${base(eventId)}/rounds/${roundId}`, data),
    removeRound: (eventId: Id, roundId: Id) => api.delete<FloorState>(`${base(eventId)}/rounds/${roundId}`),
    /** 422 with needs_confirmation + elected when a name was already elected: send again with confirm_elected. */
    setNominees: (eventId: Id, roundId: Id, names: string[], confirmElected = false) =>
        api.put<FloorState>(`${base(eventId)}/rounds/${roundId}/nominees`, { names, confirm_elected: confirmElected }),
    /** Let members put names forward for a post, or stop. */
    setNominations: (eventId: Id, roundId: Id, open: boolean) => api.post<FloorState>(`${base(eventId)}/rounds/${roundId}/nominations`, { open }),
    open: (eventId: Id, roundId: Id, minutes: number | null) => api.post<FloorState>(`${base(eventId)}/rounds/${roundId}/open`, { minutes }),
    close: (eventId: Id, roundId: Id) => api.post<FloorState>(`${base(eventId)}/rounds/${roundId}/close`),
    declare: (eventId: Id, roundId: Id, data: { winner_nominee_id: number | null; vice_nominee_id: number | null }) =>
        api.post<FloorState>(`${base(eventId)}/rounds/${roundId}/declare`, data),
    followUp: (eventId: Id, roundId: Id, nomineeIds: number[]) => api.post<FloorState>(`${base(eventId)}/rounds/${roundId}/follow-up`, { nominee_ids: nomineeIds }),
    /** Live counts: everyone sees the votes while a vote is open. */
    settings: (eventId: Id, liveCounts: boolean) => api.post<FloorState>(`${base(eventId)}/settings`, { live_counts: liveCounts }),
    end: (eventId: Id) => api.post<FloorState>(`${base(eventId)}/end`),
    reopen: (eventId: Id) => api.post<FloorState>(`${base(eventId)}/reopen`),
};

/** Members' phones (no sign-in). */
export const floorPublicApi = {
    state: (token: string) => api.get<FloorPublicState>(`/public/floor/${token}`),
    checkCode: (token: string, code: string) =>
        api.post<{ valid: boolean; name?: string | null; voted_round_ids: number[]; nominated_round_ids: number[] }>(`/public/floor/${token}/code`, { code }),
    /** One name per code per post. */
    nominate: (token: string, data: { code: string; round_id: number; name: string }) =>
        api.post<{ message: string }>(`/public/floor/${token}/nominate`, data),
    vote: (token: string, data: { code: string; round_id: number; nominee_id: number }) =>
        api.post<{ message: string }>(`/public/floor/${token}/vote`, data),
};
