/**
 * WhatsApp "click to chat" links. They open WhatsApp (app or web) with the
 * message filled in; the organiser presses Send. Free: no SMS costs.
 */
export function whatsappLink(phone: string | null | undefined, text: string): string {
    const digits = (phone ?? '').replace(/\D/g, '');
    return `https://wa.me/${digits}?text=${encodeURIComponent(text)}`;
}

/** The personal message with a voter's code. */
export function voterCodeMessage(opts: { eventName: string; voterName?: string | null; code: string; voteUrl: string; endsAt?: string | null; reminder?: boolean; floor?: boolean }): string {
    const hello = opts.voterName ? `Hello ${opts.voterName.trim().split(/\s+/)[0]},` : 'Hello,';
    const closes = opts.endsAt ? `\nVoting closes ${formatDate(opts.endsAt, true)}.` : '';
    const lead = opts.reminder
        ? `${hello} a reminder that you haven't voted in *${opts.eventName}* yet.`
        : `${hello} you're invited to vote in *${opts.eventName}*.`;
    // Floor election: one code for every vote at the meeting.
    const keep = opts.floor ? 'Use it for every vote at the meeting, and please keep it private.' : 'The code works once, so please keep it private.';
    return `${lead}\n\nYour voting code: *${opts.code}*\nVote here: ${opts.voteUrl}\n\n${keep}${closes}`;
}
