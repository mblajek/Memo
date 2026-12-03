/**
 * The releases the server can be updated to, from the list at its APP_RELEASES_URL.
 * @see {@link http://localhost:9081/api/v1/admin/developer/release}
 */
export interface ReleasesResource {
  /** The installed version: "1.2.3", "1.2.3 RC4", or "dev". */
  readonly version: string;
  readonly releases: readonly ReleaseResource[];
  /** The last install asked for, or null if there was none. */
  readonly install: ReleaseInstallResource | null;
}

export interface ReleaseResource {
  /** The version of the tag: "1.2.3" or "1.2.3-rc4". */
  readonly version: string;
  /** The address of the archive. */
  readonly url: string;
  /** Other fields of the list, as they are. */
  readonly [field: string]: string | number | boolean | null;
}

export type ReleaseInstallStatus = "requested" | "installing" | "installed" | "failed";

export interface ReleaseInstallResource {
  readonly status: ReleaseInstallStatus;
  readonly version: string;
  /** The installed version when the install started, in the form of the tag, or "dev". */
  readonly fromVersion?: string;
  readonly requestedAt?: string;
  readonly startedAt?: string;
  readonly finishedAt?: string;
  /** The step being done, or the last one done. */
  readonly step?: string;
  readonly error?: string;
  /** Where the previous code is kept, for a manual rollback. */
  readonly previousDir?: string;
}
