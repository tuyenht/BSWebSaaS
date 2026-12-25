// The jobs chosen in the box «Nâng cấp bài viết / trang» and the most they cost, worked out in the browser from the
// server's own prices (AiTextOffer), so that a tick needs no request. The server prices the start again.

/** The jobs that rewriting the whole text already does. */
const WITHIN = ['intro', 'polish'];

/** Why a job cannot be ticked: '' (it can), 'within' (the whole text is rewritten), or the server's code. */
export function upgradeOff(jobs, pick, key) {
    const job = jobs[key];
    if (! job || job.why !== '') return job?.why || 'nothing';
    if (WITHIN.includes(key) && pick.includes('rewrite')) return 'within';

    return key === 'polish' && pick.includes('intro') && job.beside === 0 ? 'nothing' : '';
}

/** The most one job costs: «polish» leaves the opening to «intro» when both are chosen. */
export function upgradePrice(jobs, pick, key) {
    return key === 'polish' && pick.includes('intro') && ! pick.includes('rewrite') && jobs.polish.beside > 0 ? jobs.polish.beside : (jobs[key]?.most ?? 0);
}

export function upgradeChosen(jobs, pick) {
    return Object.keys(jobs).filter((key) => pick.includes(key) && upgradeOff(jobs, pick, key) === '');
}

export function upgradeSum(jobs, pick) {
    const chosen = upgradeChosen(jobs, pick);

    return {
        chosen,
        most: chosen.reduce((sum, key) => sum + upgradePrice(jobs, chosen, key), 0),
        grows: chosen.reduce((sum, key) => sum + jobs[key].grows, 0),
    };
}

/** «Chọn việc nên làm»: the jobs that only add. */
export function upgradeSafe(jobs) {
    return ['headings', 'sections', 'outro'].filter((key) => upgradeOff(jobs, [], key) === '');
}

/** The ticked jobs after a refused start: those the text can still have. */
export function upgradeStill(jobs, pick) {
    return pick.filter((key) => jobs[key]?.why === '');
}

/** 18500 as the server writes it: 18.500. */
export function upgradeNumber(number) {
    return String(Math.round(number)).replace(/\B(?=(\d{3})+$)/g, '.');
}

if (typeof window !== 'undefined') {
    window.bsUpgrade = { off: upgradeOff, price: upgradePrice, sum: upgradeSum, safe: upgradeSafe, still: upgradeStill, number: upgradeNumber };
}
