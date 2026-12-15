/** SQLite lease shared by CLI and embedded delivery workers. */
import { Clock, newUuid } from "./protocol.js";
import { Store } from "./state.js";

export class WorkerLease {
  private owner = newUuid();
  private timer?: ReturnType<typeof setInterval>;
  private lost = false;
  constructor(
    private store: Store,
    private clock: Clock,
  ) {}
  acquire(): void {
    const ok = this.store.transaction((state) => {
      if (
        state.worker_lease &&
        state.worker_lease.expires_at > this.clock.now()
      )
        return false;
      state.worker_lease = {
        owner: this.owner,
        expires_at: this.clock.now() + 180,
      };
      return true;
    });
    if (!ok)
      throw new Error(
        "Another ONCF worker is already running for this database.",
      );
    this.timer = setInterval(() => {
      try {
        this.store.transaction((state) => {
          if (state.worker_lease?.owner !== this.owner) {
            this.lost = true;
            return;
          }
          state.worker_lease.expires_at = this.clock.now() + 180;
        });
      } catch {
        this.lost = true;
      }
    }, 30000);
    this.timer.unref();
  }
  assertOwned(): void {
    if (
      this.lost ||
      !this.store.transaction(
        (state) =>
          state.worker_lease?.owner === this.owner &&
          state.worker_lease.expires_at > this.clock.now(),
      )
    )
      throw new Error("The ONCF worker lease was lost.");
  }
  release(): void {
    if (this.timer) clearInterval(this.timer);
    this.store.transaction((state) => {
      if (state.worker_lease?.owner === this.owner) delete state.worker_lease;
    });
  }
}
