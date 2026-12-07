import { Project } from '../models/project.model';
import { User } from '../models/user.model';
import { EDITOR_PERMISSIONS, ProjectPermission } from '../services/collaboration.service';

export function hasProjectPermission(project: Project | undefined, user: User | null | undefined, permission: ProjectPermission): boolean {
  if (!project || !user) return false;
  if (user.role === 'admin' || project.owner_id === user.id) return true;
  const member = project.members?.find(m => m.id === user.id);
  const permissions = member?.pivot?.permissions ?? (member?.pivot?.role === 'editor' ? EDITOR_PERMISSIONS : []);
  return permissions.includes(permission);
}
