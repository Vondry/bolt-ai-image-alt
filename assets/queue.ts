/**
 * Strictly sequential job queue (one inference at a time), de-duplicated by key.
 */
export class JobQueue<T> {
    private readonly jobs: { key: string; payload: T }[] = [];
    private readonly keys = new Set<string>();
    private running: string | null = null;

    constructor(private readonly worker: (payload: T, key: string) => Promise<void>) {}

    /** @returns false when a job with the same key is already queued or running */
    enqueue(key: string, payload: T): boolean {
        if (this.keys.has(key)) {
            return false;
        }

        this.keys.add(key);
        this.jobs.push({ key, payload });
        void this.drain();

        return true;
    }

    has(key: string): boolean {
        return this.keys.has(key);
    }

    /** Queued + running jobs. */
    get size(): number {
        return this.jobs.length + (this.running !== null ? 1 : 0);
    }

    private async drain(): Promise<void> {
        if (this.running !== null) {
            return;
        }

        let job = this.jobs.shift();
        while (job) {
            this.running = job.key;
            try {
                await this.worker(job.payload, job.key);
            } catch (error) {
                console.error('[ai-alt] job failed', error);
            } finally {
                this.keys.delete(job.key);
                this.running = null;
            }
            job = this.jobs.shift();
        }
    }
}
