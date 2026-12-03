import {useMutation, useQuery} from "@tanstack/solid-query";
import {Button} from "components/ui/Button";
import {createConfirmation} from "components/ui/confirmation";
import {EmptyValueSymbol} from "components/ui/EmptyValueSymbol";
import {cx} from "components/utils/classnames";
import {FormattedDateTime} from "components/utils/date_formatting";
import {DATE_TIME_FORMAT} from "components/utils/formatting";
import {QueryBarrier} from "components/utils/QueryBarrier";
import {toastSuccess} from "components/utils/toast";
import {Admin} from "data-access/memo-api/groups/Admin";
import {ReleaseInstallResource, ReleaseInstallStatus} from "data-access/memo-api/resources/release.resource";
import {AppTitlePrefix} from "features/root/AppTitleProvider";
import {DateTime} from "luxon";
import {createMemo, For, Show, VoidComponent} from "solid-js";

/** How often the state of an install is refreshed while it is asked for or runs. */
const REFRESH_MILLIS = 3000;

function isPending(install: ReleaseInstallResource | null | undefined) {
  return install?.status === "requested" || install?.status === "installing";
}

const STATUS_CLASSES: Record<ReleaseInstallStatus, string> = {
  requested: "text-grey-text",
  installing: "text-blue-700",
  installed: "text-green-700",
  failed: "text-red-700",
};

export default (() => {
  const confirmation = createConfirmation();
  const releasesQuery = useQuery(() => ({
    ...Admin.releasesQueryOptions(),
    refetchInterval: (query) => (isPending(query.state.data?.install) ? REFRESH_MILLIS : false),
  }));
  const installMutation = useMutation(() => ({
    mutationFn: Admin.installRelease,
    meta: {isFormSubmit: true},
  }));
  /** The fields of the list other than the version and the address, in the order they come. */
  const detailFields = createMemo(() => [
    ...new Set(
      releasesQuery.data?.releases.flatMap((release) =>
        Object.keys(release).filter((field) => field !== "version" && field !== "url"),
      ),
    ),
  ]);

  async function install(version: string) {
    if (
      await confirmation.confirm({
        title: `Install ${version}`,
        body: (
          <div class="flex flex-col gap-2">
            <p>
              The install starts within a minute, run by the scheduler: it downloads the release, checks its signature,
              swaps the code and migrates the database.
            </p>
            <p>
              The app stays up meanwhile, and no dump is made. When the migration fails, the previous code is put back,
              but the database stays as the migrations left it.
            </p>
          </div>
        ),
        confirmText: "Install",
        mode: "warning",
      })
    ) {
      try {
        await installMutation.mutateAsync({version});
        toastSuccess(`The install of ${version} is requested`);
      } finally {
        void releasesQuery.refetch();
      }
    }
  }

  return (
    <>
      <AppTitlePrefix prefix="Releases" />
      <div class="p-2 flex flex-col gap-4 text-sm">
        <QueryBarrier queries={[releasesQuery]}>
          <div>
            Installed version: <span class="font-semibold">{releasesQuery.data!.version}</span>
          </div>
          <Show when={releasesQuery.data!.install}>{(install) => <InstallState install={install()} />}</Show>
          <Show
            when={releasesQuery.data!.releases.length}
            fallback={<div class="text-grey-text">No releases to install.</div>}
          >
            <div
              class="grid gap-x-4 gap-y-1 items-center w-fit"
              style={{"grid-template-columns": `repeat(${detailFields().length + 2}, auto)`}}
            >
              <div class="font-semibold contents">
                <div>Version</div>
                <For each={detailFields()}>{(field) => <div>{field}</div>}</For>
                <div />
              </div>
              <For each={releasesQuery.data!.releases}>
                {(release) => (
                  <>
                    <a href={release.url} class="font-semibold" title={release.url}>
                      {release.version}
                    </a>
                    <For each={detailFields()}>
                      {(field) => (
                        <div>
                          <Show when={release[field] != null} fallback={<EmptyValueSymbol />}>
                            {String(release[field])}
                          </Show>
                        </div>
                      )}
                    </For>
                    <Button
                      class="secondary small"
                      disabled={isPending(releasesQuery.data!.install) || installMutation.isPending}
                      onClick={() => void install(release.version)}
                    >
                      Install
                    </Button>
                  </>
                )}
              </For>
            </div>
          </Show>
        </QueryBarrier>
      </div>
    </>
  );
}) satisfies VoidComponent;

const InstallState: VoidComponent<{readonly install: ReleaseInstallResource}> = (props) => {
  const dateTime = (zulu: string | undefined) => (
    <Show when={zulu} fallback={<EmptyValueSymbol />}>
      {(zulu) => <FormattedDateTime dateTime={DateTime.fromISO(zulu())} format={DATE_TIME_FORMAT} />}
    </Show>
  );
  return (
    <div class="flex flex-col gap-1 border rounded p-2 w-fit">
      <div>
        Last install: <span class="font-semibold">{props.install.version}</span>
        <Show when={props.install.fromVersion}>{(fromVersion) => <> (over {fromVersion()})</>}</Show>,{" "}
        <span class={cx("font-semibold", STATUS_CLASSES[props.install.status])}>{props.install.status}</span>
      </div>
      <Show when={props.install.step}>{(step) => <div class="whitespace-pre-wrap">Step: {step()}</div>}</Show>
      <Show when={props.install.error}>
        {(error) => <div class="text-red-700 whitespace-pre-wrap">Error: {error()}</div>}
      </Show>
      <div class="text-grey-text">
        Requested {dateTime(props.install.requestedAt)}, started {dateTime(props.install.startedAt)}, finished{" "}
        {dateTime(props.install.finishedAt)}
      </div>
      <Show when={props.install.previousDir}>
        {(previousDir) => <div class="text-grey-text">Previous code kept in {previousDir()}</div>}
      </Show>
    </div>
  );
};
