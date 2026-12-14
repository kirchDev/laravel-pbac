export const showcase = [
  {
    badge: 'Roles and contexts',
    icon: 'lucide:layers',
    title: 'Scope a role to a team',
    description:
      'Give Dana permission to write to repositories through her team’s member role.',
    bullets: [
      {
        icon: 'lucide:users',
        label: 'Reuse role names across teams with their own grants.'
      },
      {
        icon: 'lucide:building-2',
        label: 'Check the team and its organisation together.'
      },
      {
        icon: 'lucide:globe',
        label: 'Keep global roles available in any context.'
      }
    ],
    action: {
      label: 'Use roles and contexts',
      to: '/php/guides/roles-and-contexts'
    },
    demo: {
      type: 'code',
      files: [
        {
          name: 'PHP',
          language: 'php',
          code: `<?php

use KirchDev\\Pbac\\Facades\\Pbac;

$roles = config('pbac.models.role');
$member = $roles::findOrCreate('member', $team);
$member->givePermissionTo('repositories.write');
$dana->assignRole($member, context: $team);

$allowed = Pbac::inContext(
    [$organisation, $team],
    fn () => $dana->can('repositories.write'),
);`
        },
        {
          name: 'Go',
          language: 'go',
          code: `place := pbac.In(team)
role, err := pbac.FindOrCreateRoleIn(ctx, place, "member")
if err != nil {
    return false, err
}
const ability = "repositories.write"
if err := role.GivePermissionTo(ctx, ability); err != nil {
    return false, err
}
err = pbac.AssignRoleIn(ctx, place, dana, role)
if err != nil {
    return false, err
}

scope, err := pbac.WithContexts(ctx, organisation, team)
if err != nil {
    return false, err
}
return pbac.Allows(scope, dana, ability)`
        },
        {
          name: 'Rust',
          language: 'rust',
          code: `use laravel_pbac::{ActiveContext, HasRoles, Place, Role};
use laravel_pbac::with_contexts;

let place = Place::of(&team);
let role = Role::find_or_create("member", place.clone())
    .await?;
let ability = "repositories.write";
role.give_permission_to(ability, None).await?;
dana.assign_role(&role, place).await?;

let contexts = [
    ActiveContext::of(&organisation),
    ActiveContext::of(&team),
];
let check = pbac.allows(&dana, ability, None);
let allowed = with_contexts(contexts, check).await?;`
        }
      ]
    }
  },
  {
    badge: 'Access policies',
    icon: 'lucide:shield-ban',
    title: 'Override a grant with a denial',
    description:
      'Freeze repository writes during maintenance. A stored policy entry scopes the rule to the team.',
    bullets: [
      {
        icon: 'lucide:ban',
        label: 'Block writes even for global administrators.'
      },
      {
        icon: 'lucide:user-check',
        label: 'Apply the rule to users, guests, or both.'
      },
      {
        icon: 'lucide:toggle-left',
        label: 'Disable the entry when maintenance ends.'
      }
    ],
    action: {
      label: 'Deny access with a policy',
      to: '/php/guides/deny-or-allow-with-policies'
    },
    demo: {
      type: 'code',
      files: [
        {
          name: 'PHP',
          language: 'php',
          code: `<?php

use Illuminate\\Database\\Eloquent\\Model;
use KirchDev\\Pbac\\Contracts\\AccessPolicy;
use KirchDev\\Pbac\\Facades\\Pbac;

final class FreezeWrites implements AccessPolicy
{
    public function decide(
        mixed $user,
        string $permission,
        array $contexts,
        ?Model $record,
        array $arguments,
    ): ?bool {
        return false;
    }
}

config(['pbac.policies.freeze' => FreezeWrites::class]);
Pbac::policies()->save(
    'freeze',
    appliesTo: 'all',
    permissions: ['repositories.write'],
    context: $team,
);`
        },
        {
          name: 'Go',
          language: 'go',
          code: `// Pass configurePolicies to pbac.New at startup.
func configurePolicies(cfg *pbac.Config) {
    cfg.Policies = map[string]pbac.AccessPolicy{
        "freeze": func(
            context.Context, any, string, []pbac.Target, any,
        ) (pbac.PolicyResult, error) {
            return pbac.PolicyDeny, nil
        },
    }
}

// Save the entry after the application starts.
return pbac.CreatePolicyEntry(ctx, pbac.PolicySettings{
    Name:        "freeze",
    Audience:    pbac.PolicyAll,
    Permissions: []string{"repositories.write"},
    Context:     team,
})`
        },
        {
          name: 'Rust',
          language: 'rust',
          code: `use laravel_pbac::{AccessPolicy, Context, PolicySettings};

// Register the rule in the application configuration.
config.policies.insert(
    "freeze".to_owned(),
    AccessPolicy::new(|_| Ok(Some(false))),
);

// Save the entry after the application starts.
let settings = PolicySettings {
    name: "freeze",
    applies_to: "all",
    all_permissions: false,
    permissions: &["repositories.write"],
    context: Some(Context::of(&team)),
};
pbac.policies().save(settings, None).await?;`
        }
      ]
    }
  },
  {
    badge: 'Decision tracing',
    icon: 'lucide:search-check',
    title: 'Explain an access decision',
    description:
      'Inspect the decision to understand why a permission was granted or denied.',
    bullets: [
      {
        icon: 'lucide:code',
        label: 'Read a stable reason code for the outcome.'
      },
      {
        icon: 'lucide:list-tree',
        label: 'Find the policy entry or role grant in the trace.'
      },
      {
        icon: 'lucide:eye-off',
        label: 'Redact names and IDs before logging traces in production.'
      }
    ],
    action: {
      label: 'Read decision traces',
      to: '/php/guides/find-out-why-access-was-decided'
    },
    demo: {
      type: 'code',
      files: [
        {
          name: 'PHP',
          language: 'php',
          code: `<?php

use KirchDev\\Pbac\\Facades\\Pbac;

Pbac::inContext(
    $team,
    fn () => $dana->can('repositories.write'),
);

$decision = Pbac::lastDecision();
// pbac.policy_denied
echo $decision?->reason(), PHP_EOL;
echo $decision?->trace()->formatted();`
        },
        {
          name: 'Go',
          language: 'go',
          code: `scope, err := pbac.WithContexts(ctx, team)
if err != nil {
    return err
}
decision, err := pbac.Inspect(
    scope, dana, "repositories.write",
)
if err != nil {
    return err
}
if decision != nil {
    fmt.Println(decision.Reason()) // pbac.policy_denied
    fmt.Println(decision.Trace().Formatted())
}
return nil`
        },
        {
          name: 'Rust',
          language: 'rust',
          code: `use laravel_pbac::with_contexts;

let check = pbac.inspect(&dana, "repositories.write", None);
if let Some(decision) = with_contexts([&team], check).await? {
    println!("{}", decision.reason()); // pbac.policy_denied
    println!("{}", decision.trace().formatted());
}`
        }
      ]
    }
  }
] satisfies DuxtShowcase[];
