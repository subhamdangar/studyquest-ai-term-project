"""Context-local accounting for every actual provider attempt, including fallback.
The caller reserves the full call allowance durably in Moodle before dispatch;
an ambiguous lost response never refunds that reservation automatically.
"""
from contextvars import ContextVar
from dataclasses import dataclass,field
import time

ACTIVE_BUDGET=ContextVar('studyquest_adaptive_budget',default=None)
class BudgetExceeded(RuntimeError):pass

@dataclass
class ProviderBudget:
    limit:int
    max_seconds:int=300
    attempts:list=field(default_factory=list)
    unavailable_providers:set=field(default_factory=set)
    started:float=field(default_factory=time.monotonic)
    def remaining_seconds(self):
        return max(0,self.max_seconds - (time.monotonic()-self.started))

    def reserve(self,provider,model):
        if len(self.attempts)>=self.limit or self.remaining_seconds()<=0:
            raise BudgetExceeded('Adaptive provider/time budget exhausted')
        self.attempts.append({'provider':provider,'model':model,'status':'started'})
    def result(self,status,usage=None):
        if self.attempts:
            self.attempts[-1]['status']=status
            if usage is not None:self.attempts[-1]['usage']=usage
    def __enter__(self):
        self.token=ACTIVE_BUDGET.set(self);return self
    def __exit__(self,*args):ACTIVE_BUDGET.reset(self.token)
