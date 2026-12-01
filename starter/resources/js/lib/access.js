import { permissions } from './auth';

/** True when the signed-in user holds at least one of the given permissions (no argument = open to everyone signed in). */
export function can(...needed) {
  const list = needed.flat().filter(Boolean);
  return list.length === 0 || list.some((permission) => permissions.value.includes(permission));
}
